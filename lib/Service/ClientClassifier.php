<?php
declare(strict_types=1);

namespace OCA\UserVO\Service;

/**
 * Turns the name Nextcloud stores for a login token into an app, an operating
 * system and a browser. The name is the User-Agent sent at login, a name the
 * client chose ("<host> (Desktop Client - Linux)"), or free text for an app
 * password created by hand. Nextcloud cuts names over 128 characters to 120
 * plus "…", so the end of a browser's User-Agent can be missing.
 */
class ClientClassifier {
    public const APPS = ['browser', 'desktop', 'android', 'ios', 'talk', 'dav', 'other'];
    public const SYSTEMS = ['windows', 'macos', 'linux', 'android', 'ios', 'unknown'];
    public const BROWSERS = ['firefox', 'chrome', 'edge', 'safari', 'other'];

    /**
     * @return array{app: string, system: string, browser: ?string} browser is null unless app is 'browser'
     */
    public function classify(string $name): array {
        $app = $this->app($name);

        return [
            'app' => $app,
            'system' => $this->system($name, $app),
            'browser' => $app === 'browser' ? $this->browser($name) : null,
        ];
    }

    private function app(string $name): string {
        return match (true) {
            preg_match('/\(Desktop Client - [^()]+\)$|^Mozilla\/5\.0 \([^()]+\) (?:mirall|csyncoC)\//', $name) === 1 => 'desktop',
            // "Nextcloud-Talk v1", "Nextcloud Talk v1", "<device> (Nextcloud Talk)", "<host> (Nextcloud Talk - macOS)"
            preg_match('/^Mozilla\/5\.0 \([^()]+\) Nextcloud[- ]Talk v|\((?:Nextcloud )?Talk(?: - [^()]+)?\)$/', $name) === 1 => 'talk',
            preg_match('/^Mozilla\/5\.0 \(Android[^()]*\) (?:Mobile )?(?:Nextcloud|ownCloud)-android/i', $name) === 1 => 'android',
            preg_match('/^Mozilla\/5\.0 \(iOS\) (?:Nextcloud|ownCloud)-iOS/i', $name) === 1 => 'ios',
            preg_match('/^DAV(?:x5|droid)\/|\bThunderbird\/|\b(?:accountsd|dataaccessd|remindd|CalendarAgent)\//', $name) === 1 => 'dav',
            preg_match('/^Mozilla\/5\.0 \(.*(?:Gecko\/|AppleWebKit\/)/', $name) === 1 => 'browser',
            default => 'other',
        };
    }

    private function system(string $name, string $app): string {
        // The host or device name in front is chosen by the member ("Android-PC").
        if (preg_match('/\((?:Desktop Client|(?:Nextcloud )?Talk) - ([^()]+)\)$/', $name, $matches) === 1) {
            $name = $matches[1];
        } elseif ($app === 'talk' && !str_starts_with($name, 'Mozilla/')) {
            // Only Talk for iOS leaves out the system.
            return 'ios';
        } elseif ($app === 'other') {
            return 'unknown';
        }

        return match (true) {
            preg_match('/iPhone|iPad|iPod|\(iOS\)|^iOS\//', $name) === 1 => 'ios',
            preg_match('/Android|^DAV(?:x5|droid)\//', $name) === 1 => 'android',
            str_contains($name, 'Windows') => 'windows',
            preg_match('/Macintosh|Mac ?OS/i', $name) === 1 => 'macos',
            str_contains($name, 'Linux') => 'linux',
            default => 'unknown',
        };
    }

    private function browser(string $name): string {
        return match (true) {
            preg_match('/\b(?:Edge|Edg|EdgA|EdgiOS)\/|\bEd?g?…$/u', $name) === 1 => 'edge',
            preg_match('/\b(?:OPR|SamsungBrowser|Vivaldi|YaBrowser)\/|\b(?:O|OP|OPR|V|Vi|Viv)…$/u', $name) === 1 => 'other',
            preg_match('/\b(?:Firefox|FxiOS)\//', $name) === 1 => 'firefox',
            // Android in-app browsers put "Version/4.0" before a "Chrome/" that may be cut off.
            preg_match('/\b(?:Chrome|CriOS)\/|Android.*AppleWebKit\//', $name) === 1 => 'chrome',
            preg_match('/\b(?:Version|Safari)\//', $name) === 1 => 'safari',
            default => 'other',
        };
    }
}
