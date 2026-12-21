<?php

use Razorpay\Api\Api;
use Razorpay\Api\Errors;

class RZP_EDD_Webhook
{
    /**
     * API client instance to communicate with Razorpay API
     * @var Razorpay\Api\Api
     */
    protected $api;

    /**
     * Event constants
     */
    const ORDER_PAID  = 'order.paid';

    function __construct()
    {
        $this->api = getRazorpayApiInstance();
    }

    /**
     * Process a Razorpay Webhook. We exit in the following cases:
     * - Successful processed
     * - The payment could not be confirmed with Razorpay yet: with HTTP 503, so that
     *   Razorpay delivers the event again
     *
     * It passes on the webhook in the following cases:
     * - invoice_id set in payment.authorized
     * - Invalid JSON
     * - Signature mismatch
     * - Secret isn't setup
     * - Event not recognized
     */
    public function process()
    {
        $post = file_get_contents('php://input');

        $data = json_decode($post, true);

        if (json_last_error() !== 0)
        {
            return;
        }

        $enabled = getSetting('enable_webhook');

        if (isset($enabled) === true and
            (empty($data['event']) === false))
        {
            if (isset($_SERVER['HTTP_X_RAZORPAY_SIGNATURE']) === true)
            {
                $razorpayWebhookSecret = getSetting('webhook_secret');

                //
                // If the webhook secret isn't set on wordpress, return
                //
                if (empty($razorpayWebhookSecret) === true)
                {
                    return;
                }

                try
                {
                    $this->api->utility->verifyWebhookSignature($post,
                                                                $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'],
                                                                $razorpayWebhookSecret);
                }
                catch (Errors\SignatureVerificationError $e)
                {
                    $log = array(
                        'message'   => $e->getMessage(),
                        'data'      => $data,
                        'event'     => 'razorpay.edd.signature.verify_failed'
                    );

                    error_log(json_encode($log));
                    return;
                }

                switch ($data['event'])
                {
                    case self::ORDER_PAID:
                        return $this->orderPaid($data);

                    default:
                        return;
                }
            }
        }
    }

    /**
     * Order Paid webhook
     *
     * @param array $data
     */
    protected function orderPaid(array $data)
    {
        // We don't process subscription/invoice payments here
        if (isset($data['payload']['payment']['entity']['invoice_id']) === true)
        {
            return;
        }

        // An order.paid payload carries both the payment and the order; ignore one without.
        if ((isset($data['payload']['payment']['entity']['id']) === false) or
            (isset($data['payload']['order']['entity']['id']) === false) or
            (is_string($data['payload']['payment']['entity']['id']) === false) or
            (is_string($data['payload']['order']['entity']['id']) === false))
        {
            return;
        }

        //
        // Order entity should be sent as part of the webhook payload, with the EDD
        // order id in its notes. Ignore the event unless that names an existing order.
        //
        $orderId = 0;

        if (isset($data['payload']['order']['entity']['notes']['edd_order_id']) === true)
        {
            $orderId = razorpay_parse_order_id($data['payload']['order']['entity']['notes']['edd_order_id']);
        }

        $order = ($orderId > 0) ? edd_get_payment($orderId) : false;

        // Only a pending order can be settled. A signed webhook body stays valid
        // indefinitely, so a replayed or retried order.paid must not reopen an order that
        // is complete, refunded or revoked: skipping only publish and failed let those through.
        if (($order === false) or ($order->status !== 'pending'))
        {
            return;
        }

        $razorpayPaymentId = $data['payload']['payment']['entity']['id'];
        $razorpayOrderId   = $data['payload']['order']['entity']['id'];
        $paymentIdText     = sanitize_text_field($razorpayPaymentId);

        // The payload is a snapshot from when the event was first sent: the order and
        // payment are checked as Razorpay holds them now (see razorpay_verify_payment), so
        // a replayed event cannot settle a refunded payment.
        $verdict = razorpay_verify_payment($order, $razorpayOrderId, $razorpayPaymentId);

        if ($verdict['outcome'] === RAZORPAY_EDD_RETRY)
        {
            // Not confirmed now (Razorpay unreachable, or the capture not yet visible).
            // Answer with an error, so that Razorpay delivers the event again later, and
            // check again in the background too.
            error_log(json_encode(array(
                'message'    => $verdict['reason'],
                'payment_id' => $razorpayPaymentId,
                'event'      => $data['event'],
            )));

            razorpay_schedule_recheck($orderId, $razorpayOrderId, $razorpayPaymentId);
            status_header(503);
            exit;
        }

        if ($verdict['outcome'] === RAZORPAY_EDD_REFUNDED)
        {
            razorpay_add_note_once($orderId, razorpay_payment_note($paymentIdText, $verdict['reason']));
            exit;
        }

        $success = ($verdict['outcome'] === RAZORPAY_EDD_SETTLE);
        $error   = ($success === true) ? '' : 'EDD_ERROR: Payment to Razorpay Failed. ' . $verdict['reason'];

        updateOrder($success, $paymentIdText, $orderId, $error, 'The payment has failed.');

        // Graceful exit since payment is now processed.
        exit;
    }

    /**
     * Returns the order amount, rounded as integer
     * @param EDD_Order $order EDD Order instance
     * @return int Order Amount
     */
    public function getOrderAmountAsInteger($order)
    {
        return (int) round($order->total * 100);
    }
}
