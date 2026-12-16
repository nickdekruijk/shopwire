<?php

namespace NickDeKruijk\Shopwire\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use NickDeKruijk\Shopwire\Controllers\CartController;
use NickDeKruijk\Shopwire\Events\OrderPaid;
use NickDeKruijk\Shopwire\Models\Order;
use NickDeKruijk\Shopwire\Resources\Payment;
use NickDeKruijk\Shopwire\Resources\PaymentProvider;
use NickDeKruijk\Shopwire\Shopwire;
use Throwable;

class PaymentController extends Controller
{
    /**
     * Return an instance of the payment provider set in config
     *
     * @return PaymentProvider
     */
    public static function provider()
    {
        $provider = config('shopwire.payment_provider');
        return new $provider;
    }

    /**
     * Get payment details from provider
     *
     * @param string $id
     * @return Payment
     */
    public static function payment($payment_id)
    {
        return self::provider()->payment($payment_id);
    }

    /**
     * Create payment with provider
     *
     * @param array $options
     * @return Payment
     */
    public static function create(array $options)
    {
        return self::provider()->create($options);
    }

    /**
     * Return available payment methods
     *
     * @return array
     */
    public static function methods()
    {
        return self::provider()->methods();
    }

    /**
     * Mark the order as paid and send confirmation email
     *
     * @param Order $order
     * @return void
     */
    private function markOrderAsPaid(Order $order)
    {
        // Atomically flag the order as paid. The verify redirect and the webhook
        // can arrive at the same time; only the request that actually flips the
        // flag continues, so mails, stock and events are handled exactly once.
        $updated = $order->newQuery()
            ->whereKey($order->getKey())
            ->where('paid', false)
            ->update(['paid' => true]);

        if (!$updated) {
            return;
        }

        $order->refresh();
        Shopwire::log('info', 'Verified payment: ' . $order->payment_id);

        // The order is paid from here on and this code never runs again for it,
        // so every step below is guarded on its own: a failing step is reported
        // but must not prevent the steps after it.
        if (config('shopwire.decrease_stock')) {
            try {
                $order->decreaseStock();
            } catch (Throwable $e) {
                report($e);
                Shopwire::log('error', 'Decreasing stock failed for order ' . $order->id . ': ' . $e->getMessage());
            }
        }

        foreach (['mailable_customer', 'mailable_owner'] as $mailable) {
            foreach ($this->separateRecipients($mailable, $order) as $recipient) {
                try {
                    $mail = new (config('shopwire.' . $mailable))($order);
                    $recipient ? Mail::to($recipient)->send($mail) : Mail::send($mail);
                    Shopwire::log('info', 'Mail sent (' . $mailable . '): ' . ($recipient ?: $order->customer['email']));
                } catch (Throwable $e) {
                    report($e);
                    Shopwire::log('error', 'Sending mail (' . $mailable . ') failed for order ' . $order->id . ': ' . $e->getMessage());
                }
            }
        }

        event(new OrderPaid($order));
    }

    /**
     * The recipients to send a mail to one by one, or [null] to send it once
     * to the recipients the mailable sets itself.
     *
     * With owner_email.separate each owner gets a mail of their own, with only
     * their own address in it, so a reply to the customer can't reveal the
     * addresses of the others.
     *
     * @param string $mailable
     * @param Order $order
     * @return array<int, string|null>
     */
    private function separateRecipients(string $mailable, Order $order): array
    {
        if ($mailable !== 'mailable_owner' || !config('shopwire.owner_email.separate')) {
            return [null];
        }

        try {
            $class = config('shopwire.' . $mailable);
            $recipients = method_exists($class, 'recipients') ? (new $class($order))->recipients() : [];
        } catch (Throwable $e) {
            report($e);
            $recipients = [];
        }

        return $recipients ?: [null];
    }

    /**
     * Verify if the payment is valid and handle accordingly
     * This is called by the shopwire-payment-verify route
     *
     * @return void
     */
    public function verify()
    {
        // Verify should only be called if there is an order in session
        abort_if(!Shopwire::session('order_id'), 404);

        $order = Shopwire::order();
        $payment = self::payment($order->payment_id);
        if ($payment->paid) {
            $this->markOrderAsPaid($order);
            if (!config('app.debug')) {
                CartController::empty();
            }
            Shopwire::session(['order_id' => null]);
            return redirect(config('shopwire.checkout_redirect_paid'));
        } else {
            Shopwire::log('notice', 'Failed payment: ' . $order->payment_id . ' (' . $payment->status . ')');
            Shopwire::session(['payment_error' => __('shopwire::cart.payment_' . $payment->status)]);
            return redirect(Shopwire::session('checkout_url'));
        }
    }

    /**
     * Webhook for payment provider
     * This is called by the shopwire-payment-webhook route
     *
     * @param Request $request
     * @return void
     */
    public function webhook(Request $request)
    {
        Shopwire::log('info', 'webhookPayment: ' . $request->id);
        abort_if(!$request->id, 404);
        $order = Shopwire::order($request->id);
        $payment = PaymentController::payment($order->payment_id);
        if ($payment->paid) {
            $this->markOrderAsPaid($order);
        } else {
            Shopwire::log('notice', 'Failed payment: ' . $order->payment_id . ' (' . $payment->status . ')');
        }
    }
}
