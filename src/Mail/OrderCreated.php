<?php

namespace NickDeKruijk\Shopwire\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class OrderCreated extends Mailable
{
    use Queueable, SerializesModels;

    public $order;

    /**
     * Create a new message instance.
     *
     * @return void
     */
    public function __construct($order)
    {
        $this->order = $order;
    }

    /**
     * The addresses this mail goes to, from owner_email.address: an array or a
     * comma separated string. Override it to read them from somewhere else.
     *
     * @return array<int, string>
     */
    public function recipients(): array
    {
        $addresses = implode(',', (array) config('shopwire.owner_email.address'));

        return array_values(array_unique(array_filter(array_map('trim', explode(',', $addresses)))));
    }

    /**
     * Build the message.
     *
     * @return $this
     */
    public function build()
    {
        // With owner_email.separate the controller already set one recipient.
        if (empty($this->to)) {
            $recipients = $this->recipients();
            $this->to(count($recipients) === 1 ? $recipients[0] : $recipients, config('shopwire.owner_email.name'));
        }

        return $this
            ->markdown('shopwire::mail.ordercreated')
            ->subject(__('shopwire::mail.new_webshop_order') . ' #' . $this->order->id)
            ->replyTo($this->order->customer['email'], $this->order->customer['firstname'] . ' ' . $this->order->customer['lastname'])
            ->from(config('shopwire.email_from.address'), config('shopwire.email_from.name'));
    }
}
