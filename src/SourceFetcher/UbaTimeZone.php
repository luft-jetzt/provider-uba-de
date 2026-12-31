<?php declare(strict_types=1);

namespace App\SourceFetcher;

/**
 * Das UBA rechnet ganzjährig in MEZ (UTC+1), auch im Sommer.
 *
 * Belegt durch die API-Beschreibung v4 („in CET“) und die Daten: Am 29.03.2026 gibt es die Stunde 02:00, die in
 * deutscher Ortszeit fehlt, am 25.10.2026 keine doppelte Stunde, und die NO2-Morgenspitze liegt nach der Umstellung
 * eine Stunde früher. Der Hinweis „MEZ bzw. MESZ“ in den Antworten der API stimmt für die Messwerte nicht.
 *
 * Deshalb ein fester Versatz statt „Europe/Berlin“, das im Sommer auf UTC+2 wechselt.
 */
final class UbaTimeZone
{
    private const string OFFSET = '+01:00';

    private function __construct()
    {
    }

    public static function get(): \DateTimeZone
    {
        return new \DateTimeZone(self::OFFSET);
    }
}
