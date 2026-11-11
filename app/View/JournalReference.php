<?php

namespace App\View;

/** Presentation only: never changes persisted transaction or journal identities. */
final class JournalReference
{
    public static function format(string $reference): string
    {
        $reference = trim($reference);
        if (preg_match('/^TRX-?(\d+)$/i', $reference, $match)) {
            return 'TRX-'.str_pad($match[1], 6, '0', STR_PAD_LEFT);
        }

        return $reference;
    }
}
