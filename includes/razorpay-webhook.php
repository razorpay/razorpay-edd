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
     * - Exception while fetching the payment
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

        $success = false;
        $error = "";
        $errorMessage = 'The payment has failed.';

        $razorpayPaymentId = $data['payload']['payment']['entity']['id'];
        $razorpayOrderId   = $data['payload']['order']['entity']['id'];

        $razorpayOrder = $this->getOrderEntity($razorpayOrderId, $data);

        // The payload's payment is a snapshot from when the event was first sent; fetch
        // its current state so a replayed event cannot settle a refunded payment.
        $razorpayPayment = $this->getPaymentEntity($razorpayPaymentId, $data);

        $mismatch = razorpay_order_mismatch($razorpayOrder, $order);

        // Paid but not yet captured: leave the order pending (see razorpay_check_response).
        if (($mismatch === null) and (razorpay_payment_awaiting_capture($razorpayPayment) === true))
        {
            return;
        }

        if ($mismatch === null)
        {
            $mismatch = razorpay_payment_mismatch($razorpayPayment, $razorpayOrderId);
        }

        if ($mismatch === null)
        {
            $success = true;
        }
        else
        {
            $error = 'EDD_ERROR: Payment to Razorpay Failed. ' . $mismatch;
        }

        updateOrder($success, $razorpayPaymentId, $orderId, $error, $errorMessage);

        // Graceful exit since payment is now processed.
        exit;
    }

    protected function getOrderEntity($razorpayOrderId, $data)
    {
        try
        {
            $razorpayOrder = $this->api->order->fetch($razorpayOrderId);

            // Not the order asked for (an empty or non-JSON body, say): proves nothing.
            if (razorpay_is_entity($razorpayOrder, $razorpayOrderId) === false)
            {
                throw new Exception('Unexpected response from Razorpay.');
            }
        }
        catch (Exception $e)
        {
            $log = array(
                'message'         => $e->getMessage(),
                'order_id'        => $razorpayOrderId,
                'event'           => $data['event']
            );

            error_log(json_encode($log));

            exit;
        }

        return $razorpayOrder;
    }

    protected function getPaymentEntity($razorpayPaymentId, $data)
    {
        try
        {
            $razorpayPayment = $this->api->payment->fetch($razorpayPaymentId);

            // Not the payment asked for (an empty or non-JSON body, say): proves nothing.
            if (razorpay_is_entity($razorpayPayment, $razorpayPaymentId) === false)
            {
                throw new Exception('Unexpected response from Razorpay.');
            }
        }
        catch (Exception $e)
        {
            $log = array(
                'message'         => $e->getMessage(),
                'payment_id'      => $razorpayPaymentId,
                'event'           => $data['event']
            );

            error_log(json_encode($log));

            exit;
        }

        return $razorpayPayment;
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
