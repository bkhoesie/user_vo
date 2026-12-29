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
    public const APPS = ['browser', 'desktop', 'android', 'ios', 'talk', 'dav', 'qrcode', 'other'];
    public const SYSTEMS = ['windows', 'macos', 'linux', 'android', 'ios', 'unknown'];
    public const BROWSERS = ['firefox', 'chrome', 'edge', 'safari', 'other'];

    /**
     * @param bool $session a browser session, not an app password: an app that logs
     *                      in through a web view is named like a browser
     * @return array{app: string, system: string, browser: ?string} browser is null unless app is 'browser'
     */
    public function classify(string $name, bool $session): array {
        $app = $this->app($name);
        if ($app === 'browser' && !$session) {
            $app = 'other';
        }

        return [
            'app' => $app,
            'system' => $this->system($name, $app),
            'browser' => $app === 'browser' ? $this->browser($name) : null,
        ];
    }

    /**
     * Only the program names in a client's name, for checking how clients are
     * counted. Members can type any name for an app password, so only names
     * that look like a program with a version are used ("Evas-Handy/2.0" too).
     *
     * @return ?string null if the member may have chosen the name
     */
    public function anonymize(string $name): ?string {
        $systems = 'Windows|Macintosh|macOS|Linux|FreeBSD';
        if (preg_match('/ (\((?:(?:Talk )?Desktop Client - (?:' . $systems . ')|(?:Nextcloud )?Talk(?: - (?:' . $systems . '))?|Nextcloud iOS|Android)\)?)$/', $name, $matches) === 1) {
            return '… ' . $matches[1];
        }
        // Nextcloud's names for a login without a User-Agent, and DAVx5's own name
        if (preg_match('/^(?:unknown(?: browser)?|DAV(?:x5|x⁵|droid))$/Du', $name) === 1) {
            return $name;
        }
        if ($this->app($name) === 'qrcode') {
            return 'QR Code login';
        }

        // The brackets of a User-Agent hold the system, phone model and build.
        $programs = (string)preg_replace(['/\((?:[^()]++|(?R))*+\)/', '/\(.*$/'], ' ', $name);
        if (str_starts_with($name, 'Mozilla/5.0 (')) {
            $pattern = '/ ((?:Nextcloud )?[a-z][\w+.-]*)(?:\/| v)\d/i';
        } elseif (preg_match('/^(?:Microsoft |eM )?[\w+.-]+\/v?\d+\.\d/', $name) === 1) {
            $pattern = '/(?<!\S)((?:Microsoft |eM )?[\w+.-]+)\/v?\d+\.\d/';
        } else {
            return null;
        }

        preg_match_all($pattern, $programs, $matches);

        return implode(' ', $matches[1]) ?: null;
    }

    /**
     * A token keeps the name from its login for years, so names of old app
     * versions stay in use. ClientClassifierTest lists them all.
     */
    private function app(string $name): string {
        return match (true) {
            preg_match('/\(Desktop Client - [^()]+\)$|^Mozilla\/5\.0 \([^()]+\) (?:mirall|csyncoC)\//', $name) === 1 => 'desktop',
            // One Talk for iOS version leaves out the closing bracket.
            preg_match('/^Mozilla\/5\.0 \([^()]+\) Nextcloud[- ]Talk v|\((?:Nextcloud )?Talk(?:(?: Desktop Client)? - [^()]+)?\)?$/', $name) === 1 => 'talk',
            preg_match('/^Mozilla\/5\.0 \(Android[^()]*\) (?:Mobile )?(?:Nextcloud|ownCloud)-android|. \(Android\)$/i', $name) === 1 => 'android',
            preg_match('/^Mozilla\/5\.0 \(iOS\) (?:Nextcloud|ownCloud)-iOS|\(Nextcloud iOS\)$|^Nextcloud\/.* iOS [\d.]+\) Alamofire\//i', $name) === 1 => 'ios',
            preg_match('/^DAV(?:x5|x⁵|droid)(?:\/|$)|\bThunderbird\/|\b(?:accountsd|dataaccessd|remindd|CalendarAgent|AddressBookCore|Evolution|CalDavSynchronizer|vdirsyncer)\//u', $name) === 1 => 'dav',
            // A long phone model can push the engine past the cut.
            preg_match('/^Mozilla\/5\.0 \(.*(?:Gecko\/|AppleWebKit\/|…$)/', $name) === 1 => 'browser',
            // Nextcloud's own name for a login by QR code without a one-time token, in the
            // member's language ("QR-Code-Anmeldung"): the phone app behind it is unknown.
            preg_match('/\bQR/u', $name) === 1 => 'qrcode',
            default => 'other',
        };
    }

    private function system(string $name, string $app): string {
        if ($app === 'android' || $app === 'ios') {
            return $app;
        }
        // The host name in front is chosen by the member ("Android-PC").
        if (preg_match('/\((?:Desktop Client|(?:Nextcloud )?Talk(?: Desktop Client)?) - ([^()]+)\)$/', $name, $matches) === 1) {
            $name = $matches[1];
        } elseif ($app === 'talk' && !str_starts_with($name, 'Mozilla/')) {
            // "iPhone (Nextcloud Talk)" or "Samsung SM-G991B (Nextcloud Talk)".
            return preg_match('/iPhone|iPad|iPod/i', $name) === 1 ? 'ios' : 'android';
        }

        return match (true) {
            preg_match('/\b(?:iPhone|iPad|iPod)|\(iOS\)|^iOS\//i', $name) === 1 => 'ios',
            preg_match('/Android|HarmonyOS|^DAV(?:x5|x⁵|droid)/iu', $name) === 1 => 'android',
            preg_match('/Windows|^CalDavSynchronizer\/|^Microsoft(?:-WebDAV| Office)/i', $name) === 1 => 'windows',
            preg_match('/\b(?:Macintosh|MacBook|iMac|Mac)\b|Mac[ +_]?OS|^WebDAVFS\//i', $name) === 1 => 'macos',
            preg_match('/Linux|^Evolution\//i', $name) === 1 || preg_match('/\bCrOS\b/', $name) === 1 => 'linux',
            default => 'unknown',
        };
    }

    private function browser(string $name): string {
        return match (true) {
            preg_match('/\b(?:Edge|Edg|EdgA|EdgiOS)\/|\bE(?:d(?:ge?A?)?)?…$/u', $name) === 1 => 'edge',
            preg_match('/\b(?:OPR|SamsungBrowser|Vivaldi|YaBrowser|DuckDuckGo|Ddg)\/|Safari\/[\d.]+ (?:O(?:PR?)?|V[ivald]*)…$|\bDu[uckDGo]*…$|Macintosh.*Version\/[\d.]+ Safari\/[\d.]+ D?d?g?…$/u', $name) === 1 => 'other',
            preg_match('/\b(?:Firefox|FxiOS)\//', $name) === 1 => 'firefox',
            // Android in-app browsers put "Version/4.0" before a "Chrome/" that may be cut off.
            preg_match('/\b(?:Chrome|CriOS)\/|Android.*AppleWebKit\//', $name) === 1 => 'chrome',
            preg_match('/(?:Macintosh|iPhone|iPad|iPod).*\b(?:Version|Safari)\//', $name) === 1 => 'safari',
            default => 'other',
        };
    }
}
