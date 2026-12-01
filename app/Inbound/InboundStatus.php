<?php

namespace App\Inbound;

final class InboundStatus
{
    public const PENDING = 'pending';

    public const SENDING = 'sending';

    public const SENT = 'sent';

    /** Sent, but the answer was lost. Reconcile before doing anything else. */
    public const NEEDS_VERIFICATION = 'needs_verification';
}
