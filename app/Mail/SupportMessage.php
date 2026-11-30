<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Mail\Mailables\Address;

class SupportMessage extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public $user;
    public $messageContent;

    public bool $isPriority;

    public string $planName;

    /**
     * Create a new message instance.
     */
    public function __construct($user, $messageContent, bool $priority = false, string $planName = 'free')
    {
        $this->user = $user;
        $this->messageContent = $messageContent;
        $this->isPriority = $priority;
        $this->planName = $planName;
    }

    /**
     * Priority (Pro) requests are flagged urgent in the support inbox.
     */
    public function headers(): Headers
    {
        return new Headers(
            text: $this->isPriority ? ['X-Priority' => '1 (Highest)', 'Importance' => 'High'] : [],
        );
    }

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: ($this->isPriority ? '[PRIORITY] ' : '').'New Support Request from '.$this->user->name,
            replyTo: [
                new Address($this->user->email, $this->user->name),
            ],
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        return new Content(
            view: 'emails.support',
        );
    }

    /**
     * Get the attachments for the message.
     *
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
