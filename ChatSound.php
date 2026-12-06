<?php
declare(strict_types=1);

namespace AstrX\Chat;

/**
 * The sounds the message pane plays, with no JavaScript: when something new
 * arrives that the participant wants to hear about (Settings → Sound), the
 * pane carries an <audio autoplay> with one of these, as a data: URI.
 *
 *   pm       two rising notes: a private message
 *   mention  three quick notes: someone wrote your name
 *   message  one short note: any other message
 *
 * Each is a short WAV made here (8 kHz, 8-bit mono, a few kilobytes), so no
 * file ships and none is fetched. Browsers that block autoplaying sound
 * (Tor Browser does by default) stay silent.
 */
final class ChatSound
{
    public const string PM      = 'pm';
    public const string MENTION = 'mention';
    public const string MESSAGE = 'message';

    private const int RATE = 8000;

    /** @var array<string,string> */
    private static array $cache = [];

    /** The sound as a data: URI for an <audio> element. */
    public static function dataUri(string $kind): string
    {
        return self::$cache[$kind] ??= 'data:audio/wav;base64,' . base64_encode(self::wav($kind));
    }

    /** The sound as a WAV file. */
    public static function wav(string $kind): string
    {
        $notes = match ($kind) {
            self::PM      => [[660, 0.12], [0, 0.04], [990, 0.16]],
            self::MENTION => [[880, 0.07], [0, 0.03], [880, 0.07], [0, 0.03], [1175, 0.10]],
            default       => [[740, 0.09]],
        };
        $pcm = '';
        foreach ($notes as [$freq, $secs]) {
            $n = (int) round($secs * self::RATE);
            for ($i = 0; $i < $n; $i++) {
                // A short fade in and out, so the notes don't click.
                $env = min(1.0, $i / 80, ($n - $i) / 80);
                $v   = $freq > 0 ? sin(2 * M_PI * $freq * $i / self::RATE) * 0.45 * $env : 0.0;
                $pcm .= chr(128 + (int) round($v * 127));
            }
        }
        $len = strlen($pcm);
        return 'RIFF' . pack('V', 36 + $len) . 'WAVE'
            . 'fmt ' . pack('VvvVVvv', 16, 1, 1, self::RATE, self::RATE, 1, 8)
            . 'data' . pack('V', $len) . $pcm;
    }
}
