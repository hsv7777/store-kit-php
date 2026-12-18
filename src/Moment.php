<?php

declare(strict_types=1);

namespace KrossKomm\StoreKit;

/**
 * Date et heure **avec fuseau**, au format ISO 8601 étendu :
 * `2026-11-14T15:02:00+01:00`, `2026-11-14T14:02:00Z`, fraction de seconde
 * permise. Sans fuseau, le mois de la vente serait deviné : refusé. Plus strict
 * que le serveur, jamais plus large.
 */
final class Moment
{
    private const PATTERN = '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,6}))?(Z|[+-]\d{2}:\d{2})$/D';

    /** Microsecondes depuis 1970, ou `null`. */
    public static function parse(string $text): ?int
    {
        if (preg_match(self::PATTERN, $text, $m) !== 1) {
            return null;
        }
        [$year, $month, $day, $hour, $minute, $second] = array_map('intval', array_slice($m, 1, 6));
        if (!checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }
        $offset = 0;
        $zone = $m[8];
        if ($zone !== 'Z') {
            $hours = (int) substr($zone, 1, 2);
            $minutes = (int) substr($zone, 4, 2);
            if ($hours > 23 || $minutes > 59) {
                return null;
            }
            $offset = ($zone[0] === '-' ? -1 : 1) * ($hours * 60 + $minutes) * 60;
        }
        $seconds = gmmktime($hour, $minute, $second, $month, $day, $year) - $offset;
        $fraction = $m[7] !== '' ? (int) str_pad($m[7], 6, '0') : 0;
        return $seconds * 1_000_000 + $fraction;
    }
}
