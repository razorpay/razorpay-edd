<?php
/*
Plugin Name: Razorpay for Easy Digital Download
Description: Razorpay gateway for Easy Digital Downloads
Version: 2.1.4
Stable tag: 2.1.4
Author: Team Razorpay
Author URI: http://razorpay.com
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html
*/
if (!defined('ABSPATH')) exit;

require_once __DIR__.'/includes/razorpay-webhook.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once __DIR__.'/razorpay-sdk/Razorpay.php';

use Razorpay\Api\Api;
use Razorpay\Api\Errors;

const RAZORPAY_PAYMENT_ID   = 'razorpay_payment_id';
const RAZORPAY_ORDER_ID     = 'razorpay_order_id';
const RAZORPAY_SIGNATURE    = 'razorpay_signature';

const CAPTURE            = 'capture';
const AUTHORIZE          = 'authorize';
const EDD_ORDER_ID       = 'edd_order_id';

// What razorpay_verify_payment() decides a payment does to an EDD order.
const RAZORPAY_EDD_SETTLE   = 'settle';    // it pays for the order: complete it
const RAZORPAY_EDD_FAIL     = 'fail';      // it can never pay for the order: fail it
const RAZORPAY_EDD_REFUNDED = 'refunded';  // paid, then refunded in Razorpay: note it, leave the order to the merchant
const RAZORPAY_EDD_RETRY    = 'retry';     // not confirmed yet (Razorpay unreachable, capture not through): check again later

// Background re-check of an order whose payment could not be confirmed when the buyer returned.
const RAZORPAY_EDD_RECHECK_HOOK    = 'razorpay_edd_recheck_order';
const RAZORPAY_EDD_META_ORDER_ID   = '_razorpay_order_id';
const RAZORPAY_EDD_META_PAYMENT_ID = '_razorpay_payment_id';


// registers the gateway
function razorpay_register_gateway($gateways)
{
    $gateways['razorpay'] = array(
        'admin_label'    => 'Razorpay',
        'checkout_label' => __('Razorpay', 'Razorpay')
    );

    return $gateways;
}

add_filter('edd_payment_gateways', 'razorpay_register_gateway');
add_action('admin_notices', 'razorpay_admin_notices');

add_action('edd_razorpay_cc_form', '__return_false');

function razorpay_admin_notices()
{
    if (! is_plugin_active('easy-digital-downloads/easy-digital-downloads.php')) {
        $message = '<b>' . __('Easy Digital Downloads Payment Gateway by Razorpay', 'edd-razorpay-gateway') . '</b> ' . __('add-on requires', 'edd-razorpay-gateway') . ' ' . '<a href="https://easydigitaldownloads.com" target="_new">' . __('Easy Digital Downloads', 'edd-razorpay-gateway') . '</a>' . ' ' . __('plugin. Please install and activate it.', 'edd-razorpay-gateway');
    }
    elseif (! function_exists('curl_init')) {
        $message = '<b>' . __('Easy Digital Downloads Payment Gateway by Razorpay', 'edd-razorpay-gateway') . '</b> ' . __('requires ', 'edd-razorpay-gateway') . __('PHP CURL.', 'edd-razorpay-gateway') . '</a>' . ' ' . __(' Please install/enable php_curl!', 'edd-razorpay-gateway');
    }

    echo isset($message) ? '<div id="notice" class="error"><p>' . $message.  '</p></div>' : '';
}

function razorpay_get_redirect_response()
{
    $redirect_response = $_REQUEST;

    if (isset($redirect_response['gateway']) && $redirect_response['gateway'] === 'razorpay_gateway' && isset($redirect_response['merchant_order_id']))
    {
        razorpay_check_response($redirect_response, $redirect_response['merchant_order_id']);
    }
    else
    {
        return;
    }
}

add_action('init', 'razorpay_get_redirect_response');

function razorpay_check_response($response, $order_no)
{
    $error_message = 'Payment failed. Please try again.';
    // merchant_order_id comes straight from the request.
    $order_no = razorpay_parse_order_id($order_no);

    // Only the shopper whose checkout created this order may act on it.
    if (razorpay_is_valid_callback($order_no) === false)
    {
        razorpay_debug_log('rejected an unauthorised payment-return callback.');
        return;
    }

    $order = edd_get_payment($order_no);

    if ($order === false)
    {
        edd_send_back_to_checkout();
        return;
    }

    // Already settled (for example by the order.paid webhook, or a repeated form
    // submit): never settle it again or flip it to failed. The webhook settles the
    // order in Razorpay's request, not the buyer's, so the buyer's cart is still
    // full here; empty it so the purchased items cannot be checked out again.
    if (edd_is_payment_complete($order_no) === true)
    {
        // Only a signed payment return may empty the cart, not a refresh, bookmark or link.
        if (razorpay_callback_is_signed($order_no, $response) === true)
        {
            edd_empty_cart();
        }

        edd_send_to_success_page();
        return;
    }

    // Only a pending order can be settled by the return callback.
    if ($order->status !== 'pending')
    {
        edd_send_back_to_checkout();
        return;
    }

    // The callback URL is public and order ids are guessable, so a callback that does
    // not prove itself (no payment id, or a bad signature) must not change the order:
    // anyone could otherwise mark another shopper's pending order as failed. Razorpay
    // checkout only posts here after a successful payment (closing the modal goes to
    // the checkout page), so leave the order pending and send the visitor back.
    // A missing or non-string payment id or signature is rejected here too: passed on,
    // it would reach hash_equals() in the SDK and end the request in a fatal TypeError.
    if (razorpay_callback_is_signed($order_no, $response) === false)
    {
        edd_set_error('server_direct_validation', __($error_message, 'edd-razorpay-gateway'));
        edd_send_back_to_checkout();
        return;
    }

    // The signature proves this payment id, so it is used as given to ask Razorpay about
    // the payment; what is written to the order is a sanitised copy.
    $razorpayPaymentId = $response[RAZORPAY_PAYMENT_ID];
    $paymentIdText     = sanitize_text_field($razorpayPaymentId);
    $razorpayOrderId   = EDD()->session->get(getOrderSessionKey($order_no));

    // The signature only proves the payment belongs to the Razorpay order held in the
    // session. That order may have been created for an older, smaller total, and the
    // signature stays valid after the payment is refunded, so both are checked with
    // Razorpay as they stand now (see razorpay_verify_payment).
    $verdict = razorpay_verify_payment($order, $razorpayOrderId, $razorpayPaymentId);

    if ($verdict['outcome'] === RAZORPAY_EDD_RETRY)
    {
        // The signature is valid, so the buyer has paid, but the payment could not be
        // confirmed now. Check again in the background, so the order settles even in a
        // store without the order.paid webhook, and tell the buyer it is on its way.
        razorpay_schedule_recheck($order_no, $razorpayOrderId, $razorpayPaymentId);
        razorpay_leave_order_pending($order_no, razorpay_payment_note($paymentIdText,
            $verdict['reason'] . ' The order will be checked with Razorpay again automatically.'));
        return;
    }

    if ($verdict['outcome'] === RAZORPAY_EDD_REFUNDED)
    {
        // The money went back to the buyer: nothing to settle, and not a failed payment
        // either. Leave the order for the merchant, and let the buyer check out again.
        razorpay_add_note_once($order_no, razorpay_payment_note($paymentIdText, $verdict['reason']));
        edd_set_error('server_direct_validation', __($error_message, 'edd-razorpay-gateway'));
        edd_send_back_to_checkout();
        return;
    }

    $success = ($verdict['outcome'] === RAZORPAY_EDD_SETTLE);
    $error   = ($success === true) ? '' : 'EDD_ERROR: Payment to Razorpay Failed. ' . $verdict['reason'];

    updateOrder($success, $paymentIdText, $order_no, $error, $error_message);

    // updateOrder() does nothing when a concurrent request (the order.paid webhook, or a
    // double-submitted return) settled the order first, so the buyer's session is
    // finished here too: the payment is verified, so the cart is emptied, and a failure
    // is reported on the checkout page.
    if($success === true)
    {
        edd_empty_cart();
        edd_send_to_success_page();
    }
    else
    {
        edd_set_error('server_direct_validation', __($error_message, 'edd-razorpay-gateway'));
        edd_send_back_to_checkout();
    }
}

/**
 * Check that a Razorpay order was created for this EDD order's total: the amount (in
 * the smallest currency unit) and the currency must equal the EDD order's.
 * Shared by the payment-return callback and the order.paid webhook.
 *
 * @param  array|ArrayAccess $razorpayOrder Razorpay order entity
 * @param  EDD_Payment       $order
 * @return string|null null when the Razorpay order matches the EDD order, otherwise the reason
 */
function razorpay_order_mismatch($razorpayOrder, $order)
{
    $expectedAmount = (int) round($order->total * 100);

    if ((int) $razorpayOrder['amount'] !== $expectedAmount)
    {
        return 'Amount mismatch.';
    }

    if (strtoupper((string) $razorpayOrder['currency']) !== strtoupper((string) $order->currency))
    {
        return 'Currency mismatch.';
    }

    return null;
}

/**
 * Check that a Razorpay payment, as Razorpay holds it now, may settle an EDD order: it
 * was made on the Razorpay order, nothing of it has been refunded, and it is captured
 * (or authorized, in a store that only authorizes payments). A payment signature and a
 * signed webhook body both stay valid after a refund, so neither proves this alone.
 * Shared by the payment-return callback and the order.paid webhook.
 *
 * @param  array|ArrayAccess $razorpayPayment Razorpay payment entity, freshly fetched
 * @param  string            $razorpayOrderId the Razorpay order the EDD order was paid through
 * @return string|null null when the payment may settle the order, otherwise the reason
 */
function razorpay_payment_mismatch($razorpayPayment, $razorpayOrderId)
{
    if (razorpay_entity_value($razorpayPayment, 'order_id') !== (string) $razorpayOrderId)
    {
        return 'Payment does not belong to this order.';
    }

    if ((int) razorpay_entity_value($razorpayPayment, 'amount_refunded') > 0)
    {
        return 'Payment has been refunded.';
    }

    $status = razorpay_entity_value($razorpayPayment, 'status');

    if (in_array($status, razorpay_settling_payment_statuses(), true) === false)
    {
        return 'Payment status is ' . $status . '.';
    }

    return null;
}

/**
 * Decide what a payment does to an EDD order, from the Razorpay order and payment as
 * Razorpay holds them now. Shared by the payment-return callback, the order.paid webhook
 * and the background re-check (razorpay_recheck_order).
 *
 * In a store that captures payments, a payment that is still only authorized (its capture
 * not yet through) is captured here, so that settling it never waits for a webhook, which
 * a store may not have set up.
 *
 * @param  EDD_Payment $order
 * @param  string      $razorpayOrderId   the Razorpay order the EDD order was paid through
 * @param  string      $razorpayPaymentId proven by the callback signature or a signed webhook
 * @return array       'outcome': RAZORPAY_EDD_SETTLE, _FAIL, _REFUNDED or _RETRY; 'reason': why
 */
function razorpay_verify_payment($order, $razorpayOrderId, $razorpayPaymentId)
{
    try
    {
        $api             = getRazorpayApiInstance();
        $razorpayOrder   = $api->order->fetch($razorpayOrderId);
        $razorpayPayment = $api->payment->fetch($razorpayPaymentId);

        // A response that is not the order or payment asked for, or lacks what is checked
        // below (an empty or non-JSON body, say), proves nothing: handled like an API error.
        if ((razorpay_is_entity($razorpayOrder, $razorpayOrderId, array('amount', 'currency')) === false) or
            (razorpay_is_entity($razorpayPayment, $razorpayPaymentId, array('status', 'amount', 'currency', 'amount_refunded')) === false))
        {
            throw new Exception('Unexpected response from Razorpay.');
        }
    }
    catch (Exception $e)
    {
        return razorpay_verdict(RAZORPAY_EDD_RETRY, 'Could not verify the payment with Razorpay. ' . $e->getMessage());
    }

    $mismatch = razorpay_order_mismatch($razorpayOrder, $order);

    if ($mismatch === null)
    {
        if (razorpay_entity_value($razorpayPayment, 'order_id') !== (string) $razorpayOrderId)
        {
            $mismatch = 'Payment does not belong to this order.';
        }
    }

    if ($mismatch !== null)
    {
        return razorpay_verdict(RAZORPAY_EDD_FAIL, $mismatch);
    }

    // Taken and then given back: not a failed payment, and nothing to settle either.
    if ((int) $razorpayPayment['amount_refunded'] > 0)
    {
        return razorpay_verdict(RAZORPAY_EDD_REFUNDED, 'Payment has been refunded in Razorpay, so the order was not completed. Review it before changing its status.');
    }

    if (razorpay_payment_awaiting_capture($razorpayPayment) === true)
    {
        $razorpayPayment = razorpay_capture_payment($api, $razorpayPayment);

        if ($razorpayPayment === null)
        {
            return razorpay_verdict(RAZORPAY_EDD_RETRY, 'The payment is authorized but could not be captured yet.');
        }
    }

    $mismatch = razorpay_payment_mismatch($razorpayPayment, $razorpayOrderId);

    if ($mismatch !== null)
    {
        return razorpay_verdict(RAZORPAY_EDD_FAIL, $mismatch);
    }

    return razorpay_verdict(RAZORPAY_EDD_SETTLE, '');
}

/**
 * @param  string $outcome
 * @param  string $reason
 * @return array
 */
function razorpay_verdict($outcome, $reason)
{
    return array('outcome' => $outcome, 'reason' => $reason);
}

/**
 * Capture an authorized payment for its full amount (already checked to be the order's
 * total). Razorpay refuses to capture a payment twice, so when the capture is refused,
 * because Razorpay's own automatic capture got there first, the payment is fetched again.
 *
 * @param  Razorpay\Api\Api $api
 * @param  array|ArrayAccess $razorpayPayment the authorized payment
 * @return array|ArrayAccess|null the captured payment, or null when it is not captured
 */
function razorpay_capture_payment($api, $razorpayPayment)
{
    $id = $razorpayPayment['id'];

    try
    {
        $payment  = ((is_object($razorpayPayment) === true) and (method_exists($razorpayPayment, 'capture') === true)) ?
            $razorpayPayment : $api->payment->fetch($id);
        $captured = $payment->capture(array(
            'amount'   => (int) $razorpayPayment['amount'],
            'currency' => (string) $razorpayPayment['currency'],
        ));

        if ((razorpay_is_entity($captured, $id, array('status', 'amount_refunded', 'order_id')) === true) and ($captured['status'] === 'captured'))
        {
            return $captured;
        }
    }
    catch (Exception $e)
    {
        razorpay_debug_log('capturing payment ' . $id . ' did not go through: ' . $e->getMessage());
    }

    try
    {
        $payment = $api->payment->fetch($id);

        if ((razorpay_is_entity($payment, $id, array('status', 'amount_refunded', 'order_id')) === true) and ($payment['status'] === 'captured'))
        {
            return $payment;
        }
    }
    catch (Exception $e)
    {
        razorpay_debug_log('fetching payment ' . $id . ' after capturing it failed: ' . $e->getMessage());
    }

    return null;
}

/**
 * Whether a Razorpay API response is the entity that was fetched, with the fields the
 * caller reads from it.
 *
 * @param  array|ArrayAccess $entity Razorpay entity
 * @param  string            $id     the id it was fetched by
 * @param  array             $fields fields that must be present
 * @return bool
 */
function razorpay_is_entity($entity, $id, $fields = array())
{
    if ((isset($entity['id']) === false) or ($entity['id'] !== $id))
    {
        return false;
    }

    foreach ($fields as $field)
    {
        if (isset($entity[$field]) === false)
        {
            return false;
        }
    }

    return true;
}

/**
 * A field of a Razorpay entity as a string, '' when absent (the SDK's entities do not
 * check that a field exists before reading it).
 *
 * @param  array|ArrayAccess $entity
 * @param  string            $field
 * @return string
 */
function razorpay_entity_value($entity, $field)
{
    return (isset($entity[$field]) === true) ? (string) $entity[$field] : '';
}

/**
 * @param  string $paymentId
 * @param  string $text
 * @return string an order note about the payment
 */
function razorpay_payment_note($paymentId, $text)
{
    return 'Razorpay Transaction ID: ' . $paymentId . "\nEDD_ERROR: " . $text;
}

/**
 * Add an order note unless the order already has it, so a repeated callback, webhook
 * delivery or re-check does not pile up copies.
 *
 * @param  int    $order_no
 * @param  string $note
 * @return bool   whether it was added
 */
function razorpay_add_note_once($order_no, $note)
{
    $normalise = function ($text)
    {
        return trim(preg_replace('/\s+/', ' ', wp_strip_all_tags(html_entity_decode((string) $text, ENT_QUOTES, 'UTF-8'))));
    };

    foreach ((array) edd_get_payment_notes($order_no) as $existing)
    {
        // EDD 3 notes carry ->content; EDD 2 notes are comments.
        $content = isset($existing->content) ? $existing->content : (isset($existing->comment_content) ? $existing->comment_content : '');

        if ($normalise($content) === $normalise($note))
        {
            return false;
        }
    }

    edd_insert_payment_note($order_no, $note);

    return true;
}

/**
 * Write to EDD's debug log (Downloads > Tools > Debug Log) when it is enabled.
 * @param string $message
 */
function razorpay_debug_log($message)
{
    if (function_exists('edd_debug_log') === true)
    {
        edd_debug_log('Razorpay: ' . $message);
    }
}

/**
 * Whether EDD 3 or later runs, which keeps orders in their own table, not as posts.
 * @return bool
 */
function razorpay_is_edd3()
{
    return ((defined('EDD_VERSION') === true) and (version_compare(EDD_VERSION, '3.0', '>=') === true));
}

/**
 * Seconds to wait before each background re-check of an order whose payment could not be
 * confirmed: about 15 hours in all, well inside the days for which Razorpay keeps an
 * uncaptured payment before refunding it.
 * @return array
 */
function razorpay_recheck_delays()
{
    return array(120, 600, 1800, 7200, 43200);
}

/**
 * Schedule a re-check of a pending order's payment with Razorpay (WP-Cron), so the order
 * settles once Razorpay can confirm the payment, with or without the order.paid webhook.
 * The ids are kept on the order for the re-check.
 *
 * @param  int    $order_no
 * @param  string $razorpayOrderId
 * @param  string $razorpayPaymentId
 * @param  int    $attempt 0 for the first re-check
 * @return bool   false when every re-check has been used
 */
function razorpay_schedule_recheck($order_no, $razorpayOrderId, $razorpayPaymentId, $attempt = 0)
{
    $delays = razorpay_recheck_delays();

    if ($attempt >= count($delays))
    {
        return false;
    }

    edd_update_payment_meta($order_no, RAZORPAY_EDD_META_ORDER_ID, (string) $razorpayOrderId);
    edd_update_payment_meta($order_no, RAZORPAY_EDD_META_PAYMENT_ID, (string) $razorpayPaymentId);

    $args = array((int) $order_no, (int) $attempt);

    if (wp_next_scheduled(RAZORPAY_EDD_RECHECK_HOOK, $args) === false)
    {
        wp_schedule_single_event(time() + $delays[$attempt], RAZORPAY_EDD_RECHECK_HOOK, $args);
    }

    return true;
}

/**
 * Re-check a pending order's payment with Razorpay (see razorpay_schedule_recheck).
 * @param int $order_no
 * @param int $attempt
 */
function razorpay_recheck_order($order_no, $attempt = 0)
{
    $order_no = razorpay_parse_order_id($order_no);
    $order    = ($order_no > 0) ? edd_get_payment($order_no) : false;

    // Settled meanwhile (by the webhook, say), or gone.
    if (($order === false) or ($order->status !== 'pending'))
    {
        return;
    }

    // As proven by the callback signature or the signed webhook that scheduled the re-check.
    $razorpayOrderId   = (string) edd_get_payment_meta($order_no, RAZORPAY_EDD_META_ORDER_ID, true);
    $razorpayPaymentId = (string) edd_get_payment_meta($order_no, RAZORPAY_EDD_META_PAYMENT_ID, true);
    $paymentIdText     = sanitize_text_field($razorpayPaymentId);

    if (($razorpayOrderId === '') or ($razorpayPaymentId === ''))
    {
        return;
    }

    $verdict = razorpay_verify_payment($order, $razorpayOrderId, $razorpayPaymentId);

    razorpay_debug_log('re-check ' . ((int) $attempt + 1) . ' of order ' . $order_no . ': ' . $verdict['outcome'] . ' ' . $verdict['reason']);

    if ($verdict['outcome'] === RAZORPAY_EDD_RETRY)
    {
        if (razorpay_schedule_recheck($order_no, $razorpayOrderId, $razorpayPaymentId, (int) $attempt + 1) === false)
        {
            razorpay_add_note_once($order_no, razorpay_payment_note($paymentIdText, 'The payment could not be confirmed with Razorpay after ' .
                count(razorpay_recheck_delays()) . ' attempts. Check it in the Razorpay Dashboard and update the order by hand. ' . $verdict['reason']));
        }
        return;
    }

    if ($verdict['outcome'] === RAZORPAY_EDD_REFUNDED)
    {
        razorpay_add_note_once($order_no, razorpay_payment_note($paymentIdText, $verdict['reason']));
        return;
    }

    $success = ($verdict['outcome'] === RAZORPAY_EDD_SETTLE);

    updateOrder($success, $paymentIdText, $order_no, ($success === true) ? '' : 'EDD_ERROR: Payment to Razorpay Failed. ' . $verdict['reason'], '');
}

add_action(RAZORPAY_EDD_RECHECK_HOOK, 'razorpay_recheck_order', 10, 2);

/**
 * Razorpay payment statuses that may settle an EDD order: captured, and also authorized
 * when the store's Payment Action is Authorize (the merchant captures payments later).
 *
 * @return array
 */
function razorpay_settling_payment_statuses()
{
    if (getSetting('payment_action') === AUTHORIZE)
    {
        return array('captured', 'authorized');
    }

    return array('captured');
}

/**
 * Whether the payment is authorized but, in a store that captures payments, not yet
 * captured: paid, so the order must not fail, but not yet able to settle it.
 *
 * @param  array|ArrayAccess $razorpayPayment Razorpay payment entity
 * @return bool
 */
function razorpay_payment_awaiting_capture($razorpayPayment)
{
    return ((razorpay_entity_value($razorpayPayment, 'status') === 'authorized') and
            (in_array('authorized', razorpay_settling_payment_statuses(), true) === false));
}

/**
 * Leave a paid order pending, to be settled by the background re-check or the order.paid
 * webhook: note why on the order, then send the buyer to the receipt (which shows the
 * order as pending, under the notice from razorpay_payment_confirm_content) with an empty
 * cart, not back to checkout where they could pay again.
 *
 * @param int    $order_no
 * @param string $note
 */
function razorpay_leave_order_pending($order_no, $note)
{
    razorpay_add_note_once($order_no, $note);
    edd_empty_cart();

    // EDD runs the edd_payment_confirm_razorpay filter that adds the notice on the
    // confirmation page (EDD 3: falls back to the success page when none is set) or on
    // the success page (EDD 2, which has neither that page nor edd_redirect()).
    $page = function_exists('edd_get_confirmation_page_uri') ? edd_get_confirmation_page_uri() : edd_get_success_page_uri();
    $url  = add_query_arg('payment-confirmation', 'razorpay', $page);

    if (function_exists('edd_redirect') === true)
    {
        edd_redirect($url);
    }
    else
    {
        // What edd_redirect() does in EDD 3.
        wp_safe_redirect(esc_url_raw($url));
        edd_die();
    }
}

/**
 * Notice on the success page when the payment-return callback could not confirm the
 * payment with Razorpay (see razorpay_check_response). The receipt below it shows the
 * order as pending until the background re-check or the order.paid webhook settles it.
 *
 * @param  string $content success page content
 * @return string
 */
function razorpay_payment_confirm_content($content)
{
    $notice = '<div class="edd-alert edd-alert-warn"><p>' .
        esc_html__('We could not confirm your payment with Razorpay yet. If you were charged, your order will be updated shortly.', 'edd-razorpay-gateway') .
        '</p></div>';

    return $notice . $content;
}

add_filter('edd_payment_confirm_razorpay', 'razorpay_payment_confirm_content');

function updateOrder($success, $razorpayPaymentId, $order_no, $error, $error_message)
{
    // The buyer's return and the order.paid webhook (or a double-submitted return) can
    // arrive together: settle an order in one request at a time.
    $lock = razorpay_lock_order($order_no);

    if ($lock === false)
    {
        // Another request is still settling this order.
        razorpay_debug_log('order ' . $order_no . ' not settled: another request held its lock for 15 seconds.');
        return;
    }

    // Only a pending order may be settled or failed. A payment signature, like a signed
    // webhook body, stays valid indefinitely, so replaying one must never reopen an order
    // that is complete, refunded or revoked. The callers check this too; checking here,
    // under the lock and against the stored status, covers every path that changes an
    // order, including a request that settled it a moment ago.
    $status = razorpay_stored_order_status($order_no);

    if ($status !== 'pending')
    {
        razorpay_debug_log('order ' . $order_no . ' not settled: its stored status is ' . var_export($status, true) . ', not pending.');
        razorpay_unlock_order($order_no, $lock);
        return;
    }

    if ($success === true)
    {
        $comments = __( 'Razorpay Transaction ID: ', 'edd-razorpay-gateway' ) . $razorpayPaymentId . "\n";
        $response_text = 'publish';
        $comments .= $response_text;
        $comments = html_entity_decode( $comments, ENT_QUOTES, 'UTF-8' );

        razorpay_update_order_excerpt($order_no, $comments);
        // Record the Razorpay payment as the order's transaction: shown on the order
        // in the admin, and how EDD finds an order by its payment.
        edd_set_payment_transaction_id($order_no, $razorpayPaymentId);
        edd_update_payment_status($order_no, 'publish');

        edd_insert_payment_note($order_no, $comments);
    }
    else
    {
        $comments = '';

        if (isset($razorpayPaymentId))
        {
            $comments = __( 'Razorpay Transaction ID: ', 'edd-razorpay-gateway' ) . $razorpayPaymentId . "\n";
        }

        $comments .= $error;
        $comments = html_entity_decode( $comments, ENT_QUOTES, 'UTF-8' );

        razorpay_update_order_excerpt($order_no, $comments);
        edd_update_payment_status($order_no, 'failed' );

        edd_insert_payment_note($order_no, $comments);
    }

    // The buyer's cart and the checkout error are the payment-return callback's to set:
    // this also runs for the webhook and the background re-check, which have no buyer.
    razorpay_unlock_order($order_no, $lock);
}

/**
 * EDD 2 orders are edd_payment posts, and keep the last Razorpay note as their excerpt.
 * EDD 3 orders are not posts: a post with the same id is some unrelated page or post,
 * which must not be touched.
 *
 * @param int    $order_no
 * @param string $comments
 */
function razorpay_update_order_excerpt($order_no, $comments)
{
    if (razorpay_is_edd3() === true)
    {
        return;
    }

    wp_update_post(array(
        'ID'           => $order_no,
        'post_excerpt' => $comments
    ));
}

/**
 * Take a lock on settling one order, waiting up to 15 seconds for another request to
 * finish with it. A MySQL named lock is released when the request's database connection
 * closes, so a request that dies cannot leave the order locked.
 *
 * @param  int $order_no
 * @return bool|null true when held; false when another request still holds it; null when
 *                   the database has no named locks (the order is then settled unlocked)
 */
function razorpay_lock_order($order_no)
{
    global $wpdb;

    $suppress = $wpdb->suppress_errors();
    $result   = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', razorpay_order_lock_name($order_no), 15));
    $wpdb->suppress_errors($suppress);

    if ($result === null)
    {
        return null;
    }

    return ((int) $result === 1);
}

/**
 * Release a lock taken by razorpay_lock_order().
 * @param int       $order_no
 * @param bool|null $lock what razorpay_lock_order() returned
 */
function razorpay_unlock_order($order_no, $lock)
{
    global $wpdb;

    if ($lock === true)
    {
        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', razorpay_order_lock_name($order_no)));
    }
}

/**
 * Named locks are server-wide, so the name is scoped to this site's database and tables.
 * @param  int $order_no
 * @return string
 */
function razorpay_order_lock_name($order_no)
{
    global $wpdb;

    return 'rzp_edd_' . md5(DB_NAME . '|' . $wpdb->prefix) . '_' . (int) $order_no;
}

/**
 * An order's status as stored now, read past EDD's caches, which can still hold the
 * status the order had when this request loaded it.
 * @param  int $order_no
 * @return string|null null when there is no such order
 */
function razorpay_stored_order_status($order_no)
{
    global $wpdb;

    // EDD 3 keeps orders in their own table; EDD 2 keeps them as edd_payment posts.
    if (razorpay_is_edd3() === true)
    {
        $table = (empty($wpdb->edd_orders) === false) ? $wpdb->edd_orders : $wpdb->prefix . 'edd_orders';

        return $wpdb->get_var($wpdb->prepare("SELECT status FROM {$table} WHERE id = %d", $order_no));
    }

    return $wpdb->get_var($wpdb->prepare("SELECT post_status FROM {$wpdb->posts} WHERE ID = %d AND post_type = 'edd_payment'", $order_no));
}

function razorpay_get_customer_data($purchase_data)
{
    $language   = strtoupper(substr(get_bloginfo('language') , 0, 2));
    $firstname  = $purchase_data['user_info']['first_name'];
    $lastname   = $purchase_data['user_info']['last_name'];
    $email      = isset($purchase_data['user_email']) ? $purchase_data['user_email'] : $purchase_data['user_info']['email'];

    if (empty($firstname) || empty($lastname))
    {
        $name = $firstname.$lastname;
        list($firstname, $lastname) = preg_match('/\s/', $name) ? explode(' ', $name, 2) : array($name, $name);
    }

    $customer_data = array(
        'name'      => $firstname . ' '. $lastname,
        'email'     => $email,
        'currency'  => edd_get_currency(),
        'use_utf8'  => 1,
        'lang'      => $language
    );

    return $customer_data;
}

/**
 * Verify the signature on payment success
 * @param  int $order_no
 * @param  array $response
 * @return
 */
function verifySignature(int $order_no, array $response)
{
    $api = getRazorpayApiInstance();

    $attributes = array(
        RAZORPAY_PAYMENT_ID => $response[RAZORPAY_PAYMENT_ID],
        RAZORPAY_SIGNATURE  => $response[RAZORPAY_SIGNATURE],
    );

    $sessionKey = getOrderSessionKey($order_no);
    $attributes[RAZORPAY_ORDER_ID] = EDD()->session->get($sessionKey);

    $api->utility->verifyPaymentSignature($attributes);
}

/**
 * Create the session key name
 * @param  int $order_no
 * @return
 */
function getOrderSessionKey($order_no)
{
    return RAZORPAY_ORDER_ID . $order_no;
}

/**
 * Read an EDD order id from untrusted input (the callback request, or a webhook's order
 * notes): a positive whole number, otherwise 0. Anything else, such as "12abc" or an
 * array, is refused rather than cast.
 * @param  mixed $value
 * @return int
 */
function razorpay_parse_order_id($value)
{
    if ((is_int($value) === false) and (is_string($value) === false))
    {
        return 0;
    }

    $value = (string) $value;

    return (ctype_digit($value) === true) ? (int) $value : 0;
}

/**
 * Authorises a payment-return callback: only the shopper whose checkout created the order holds its Razorpay order id in session.
 * @param  int $order_no
 * @return bool
 */
function razorpay_is_valid_callback($order_no)
{
    return (($order_no > 0) and (empty(EDD()->session->get(getOrderSessionKey($order_no))) === false));
}

/**
 * Whether the callback carries a valid Razorpay payment signature for this order.
 * @param  int   $order_no
 * @param  array $response
 * @return bool
 */
function razorpay_callback_is_signed($order_no, $response)
{
    foreach (array(RAZORPAY_PAYMENT_ID, RAZORPAY_SIGNATURE) as $field)
    {
        if ((empty($response[$field]) === true) or (is_string($response[$field]) === false))
        {
            return false;
        }
    }

    try
    {
        verifySignature($order_no, $response);
    }
    catch (Errors\SignatureVerificationError $e)
    {
        return false;
    }

    return true;
}

/**
* Return Wordpress plugin settings
* @param  string $key setting key
* @return mixed setting value
*/
function getSetting($key)
{
    global $edd_options;

    if(isset($edd_options[$key]))
    {
        return $edd_options[$key];
    }
    return;
}

/**
* @codeCoverageIgnore
*/
function getRazorpayApiInstance()
{
    $key    = getSetting('key_id');
    $secret = getSetting('key_secret');

    return new Api($key, $secret);
}

/**
 * Create razorpay order id
 * @param  int    $order_no
 * @param  array  $payment
 * @return string
 */
function createRazorpayOrderId(int $order_no, array $payment)
{
    $api = getRazorpayApiInstance();

    $data = array(
        'receipt'         => (string) $order_no,
        'amount'          => (int) round($payment['price'] * 100),
        'currency'        => $payment['currency'],
        'payment_capture' => (getSetting('payment_action') === AUTHORIZE) ? 0 : 1,
        'notes'           => array(
            EDD_ORDER_ID  => (string) $order_no,
        ),
    );

    try
    {
        $razorpayOrder = $api->order->create($data);
    }
    catch (Exception $e)
    {
        return $e;
    }

    $razorpayOrderId = $razorpayOrder['id'];

    $sessionKey = getOrderSessionKey($order_no);

    EDD()->session->set($sessionKey, $razorpayOrderId);

    return $razorpayOrderId;
}

function razorpay_process_payment($purchase_data)
{
    $payment_code       = 'razorpay';
    $customer_data      = razorpay_get_customer_data($purchase_data);
    $purchase_summary   = edd_get_purchase_summary($purchase_data);
    $mod_version        = get_plugin_data(plugin_dir_path(__FILE__) . 'razorpay-edd.php')['Version'];

    // Config data
    $config_data = array(
        'return_url'            => get_permalink(getSetting('success_page')),
        'return_method'         => 'POST',
        'error_return_url'      => edd_get_checkout_uri() . '?payment-mode=' . $purchase_data['post_data']['edd-gateway'],
        'error_return_method'   => 'POST'
    );

    /**********************************
    * set up the payment details      *
    **********************************/

    $payment = array(
        'price'         => $purchase_data['price'],
        'date'          => $purchase_data['date'],
        'user_email'    => $purchase_data['user_email'],
        'purchase_key'  => $purchase_data['purchase_key'],
        'currency'      => getSetting('currency'),
        'downloads'     => $purchase_data['downloads'],
        'cart_details'  => $purchase_data['cart_details'],
        'user_info'     => $purchase_data['user_info'],
        'status'        => 'pending'
    );

    $order_no = edd_insert_payment($payment);

    $razorpayOrderId = createRazorpayOrderId($order_no, $payment);

    $purchase_data = array(
        'key_id'                      => getSetting('key_id'),
        'amount'                      => $payment['price'] * 100,
        'merchant_order'              => $order_no,
        'currency'                    => $payment['currency'],
        'email'                       => $payment['user_info']['email'],
        'name'                        => $customer_data['name'],
        'config'                      => $config_data,
        'merchant_name'               => getSetting('override_merchant_name'),
        'razorpay_order_id'           => $razorpayOrderId,
        'callback_url'                => $config_data['return_url'] . "?gateway=razorpay_gateway&merchant_order_id=$order_no",
        'integration'                 => 'edd',
        'integration_version'         => $mod_version,
        'integration_parent_version'  => EDD_VERSION,
        'integration_type'            => 'plugin'
    );

    $errors = edd_get_errors();

    if (!$errors)
    {
        $html = '
        <!doctype html>
        <html>
          <head>
            <title>Razorpay</title>
            <meta name="viewport" content="user-scalable=no,width=device-width,initial-scale=1,maximum-scale=1">
            <meta http-equiv="pragma" content="no-cache">
            <meta http-equiv="cache-control" content="no-cache">
            <meta http-equiv="expires" content="0">
            <style>
                img{max-width: 100%; height: auto;}
                body{font-family: ubuntu,helvetica,verdana,sans-serif; font-size: 14px; text-align: center; color: #414141; padding-top: 40px; line-height: 24px;background:#fff;}
                label{position: absolute; top: 0; left: 0; right: 0; height: 100%; line-height: 32px; padding-left: 30px;}
                input[type=button]{
                    font-family: inherit;
                    padding: 12px 20px;
                    text-decoration: none;
                    border-radius: 2px;
                    border: 0;
                    width: 124px;
                    background: none;
                    margin: 0 5px;
                    color: #fff;
                    cursor: pointer;
                    -webkit-appearance: none;
                }
                input[type=button]:hover{background-image: linear-gradient(transparent,rgba(0,0,0,.05) 40%,rgba(0,0,0,.1))}
                .grey{color: #777; margin-top: 20px; font-size: 12px; line-height: 18px;}
                .danger{background-color: #EF6050!important}
                .success{background-color: #61BC6D!important}
            </style>
            <script src="https://checkout.razorpay.com/v1/checkout.js"></script>
            <script>
                var options = {
                    "key": "' . $purchase_data['key_id'] . '",
                    "amount": ' . $purchase_data['amount'] . ',
                    "name": "' . $purchase_data['merchant_name'] . '",
                    "currency": "' . $purchase_data['currency'] . '",
                    "order_id": "' . $purchase_data['razorpay_order_id'] . '",
                    "description": "' . $purchase_summary . '",
                    "callback_url": "' . $purchase_data['callback_url'] . '",
                    "handler": function (response) {
                        document.getElementById("razorpay_id").value = response.razorpay_payment_id;
                        document.getElementById("razorpay_order_id").value = response.razorpay_order_id;
                        document.getElementById("razorpay_signature").value = response.razorpay_signature;
                        document.getElementById("razorpay").submit();
                    },
                    "modal": {
                        "ondismiss": function() {
                            window.location.href = "' . $config_data['error_return_url'] . '";
                        }
                    },
                    "prefill": {
                        "name": "' . $purchase_data['name'] . '",
                        "email": "' . $purchase_data['email'] . '"
                    },
                    "notes": {
                        "edd_order_id": "' . $purchase_data['merchant_order'] . '"
                    },
                    "_": {
                        "integration": "' . $purchase_data['integration'] . '",
                        "integration_version": "' . $purchase_data['integration_version'] . '",
                        "integration_parent_version": "' . $purchase_data['integration_parent_version'] . '",
                        "integration_type": "' . $purchase_data['integration_type'] . '"
                    },
                };
                var rzp = new Razorpay(options);
                rzp.open();

                function openRazorpay()
                {
                    rzp.open();
                }

                function cancel(e)
                {
                    window.location.href = "' . $config_data['error_return_url'] . '";
                }
            </script>
          </head>
          <body>
            <h3>Razorpay Payment</h3>
            Please wait...<br>
            <p>
                <input type="button" value="Pay" onclick="openRazorpay(this)" class="success">
                <input type="button" value="Cancel" onclick="cancel(this)" class="danger">

                <form action="' . $config_data['return_url'] . '" method="' . $config_data['return_method'] . '" id="razorpay">
                    <input type="hidden" name="merchant_order_id" value="' . $purchase_data['merchant_order']  . '">
                    <input type="hidden" name="razorpay_payment_id" id="razorpay_id">
                    <input type="hidden" name="razorpay_order_id" id="razorpay_order_id">
                    <input type="hidden" name="razorpay_signature" id="razorpay_signature">
                    <input type="hidden" name="gateway" value="razorpay_gateway">
                </form>
            </p>
            <p>

            </p>
            <p class="grey">
            </p>
            </form>
          </body>
        </html>';

        echo $html;
        exit;
    }
}
add_action('edd_gateway_razorpay', 'razorpay_process_payment');

function razorpay_add_settings($settings)
{
    $webhookUrl = esc_url(admin_url('admin-post.php')) . '?action=rzp_edd_webhook';

    $razorpay_settings = array(
        array(
            'id'   => 'razorpay_settings',
            'name' => '<strong>' . __('Razorpay', 'razorpay') . '</strong>',
            'desc' => __('Configure the Razorpay settings', 'razorpay'),
            'type' => 'header'
        ),
        array(
            'id'   => 'title',
            'name' => __('Title:', 'razorpay'),
            'desc' => __('This controls the title which the user sees during checkout.', 'razorpay'),
            'type' => 'text',
            'size' => 'regular'
        ),
        array(
            'id'   => 'description',
            'name' => __('Description', 'razorpay'),
            'type' => 'textarea',
            'desc' => __('This controls the description which the user sees during checkout.', 'razorpay'),
        ),
        array(
            'id'   => 'key_id',
            'name' => __('Key ID', 'razorpay'),
            'desc' => __('The key Id and key secret can be generated from "API Keys" section of Razorpay Dashboard. Use test or live for test or live mode.', 'razorpay'),
            'type' => 'text',
            'size' => 'regular'
        ),
        array(
            'id'   => 'key_secret',
            'name' => __('Key Secret', 'razorpay'),
            'desc' => __('The key Id and key secret can be generated from "API Keys" section of Razorpay Dashboard. Use test or live for test or live mode.', 'razorpay'),
            'type' => 'text',
            'size' => 'regular'
        ),
        array(
            'id'   => 'payment_action',
            'name' => __('Payment Action', 'razorpay'),
            'desc' => __('Payment action on order compelete.', 'razorpay'),
            'type' => 'select',
            'size' => 'regular',
            'default' => CAPTURE,
            'options' => array(
                CAPTURE   => 'Authorize and Capture',
                AUTHORIZE => 'Authorize',
            )
        ),
        array(
            'id'   => 'override_merchant_name',
            'name' => __('Merchant Name', 'razorpay'),
            'desc' => __('Merchant name to be displayed on Razorpay screen.', 'razorpay'),
            'type' => 'text',
            'size' => 'regular'
        ),
        array(
            'id'   => 'enable_webhook',
            'type' => 'checkbox',
            'name' => __( 'Enable Webhook', 'razorpay' ),
            'desc' => __( 'Enable Razorpay Webhook <a href="https://dashboard.razorpay.com/#/app/webhooks">here</a> with the URL listed below.' ). '<br/>' . __( '<span>'.$webhookUrl.'</span><br/><br/>Instructions and guide to <a href="https://github.com/razorpay/razorpay-woocommerce/wiki/Razorpay-Woocommerce-Webhooks">Razorpay webhooks</a>', 'razorpay' ),
        ),
        array(
            'id'   => 'webhook_secret',
            'name' => __('Webhook Secret', 'razorpay'),
            'desc' => __('<br/> Webhook secret is used for webhook signature verification. This has to match the one added <a href="https://dashboard.razorpay.com/#/app/webhooks">here</a>', 'razorpay'),
            'type' => 'text',
            'size' => 'regular',
        ),
    );

    return array_merge($settings, $razorpay_settings);
}

add_filter('edd_settings_gateways', 'razorpay_add_settings');

add_action('admin_post_nopriv_rzp_edd_webhook', 'razorpay_edd_webhook_init', 10);

// This is set to a priority of 10
function razorpay_edd_webhook_init()
{
    $rzpWebhook = new RZP_EDD_Webhook();

    $rzpWebhook->process();
}
