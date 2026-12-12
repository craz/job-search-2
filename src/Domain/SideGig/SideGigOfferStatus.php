<?php
declare(strict_types=1);

namespace JobSearch\Domain\SideGig;

/**
 * Воронка MVP подработок (не CRM).
 */
final class SideGigOfferStatus
{
    public const FOUND = 'found';
    public const SCORED = 'scored';
    public const SHORTLISTED = 'shortlisted';
    public const PREPARED = 'prepared';
    public const NEGOTIATING = 'negotiating';
    public const AGREED = 'agreed';
    public const IN_PROGRESS = 'in_progress';
    public const PAID = 'paid';

    /** @return list<string> */
    public static function all(): array
    {
        return [
            self::FOUND,
            self::SCORED,
            self::SHORTLISTED,
            self::PREPARED,
            self::NEGOTIATING,
            self::AGREED,
            self::IN_PROGRESS,
            self::PAID,
        ];
    }

    public static function normalize(string $status): string
    {
        $s = strtolower(trim($status));
        return in_array($s, self::all(), true) ? $s : self::FOUND;
    }
}
