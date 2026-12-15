<?php

namespace App\Support;

/**
 * Rules for short text a user types and other screens display: recipe names
 * and bean labels.
 */
final class DisplayText
{
    /**
     * Rejects control characters, and the bidirectional overrides that can make
     * text display differently from how it reads — the classic way to make one
     * name look like another.
     */
    public const PATTERN = '/^[^\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]+$/u';

    /**
     * Runs of whitespace collapse to one space, so text cannot be padded out
     * into something that looks empty or misaligned.
     */
    public static function tidy(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }
}
