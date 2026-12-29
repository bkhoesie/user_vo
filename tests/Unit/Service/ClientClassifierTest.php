<?php
namespace OCA\UserVO\Tests\Unit\Service;

use OCA\UserVO\Service\ClientClassifier;
use Test\TestCase;

/**
 * Names as the clients send them at login (checked against their sources, old
 * versions included),
 * shortened the way Nextcloud stores them.
 */
class ClientClassifierTest extends TestCase {
	/** Same as OC\Authentication\Token\Manager::generateToken(). */
	private static function stored(string $name): string {
		return mb_strlen($name) > 128 ? mb_substr($name, 0, 120) . '…' : $name;
	}

	/** One method, not a data provider: annotations vs. attributes differ across the PHPUnit versions in CI. */
	public function testKnownClients(): void {
		$cases = [
			// Nextcloud apps
			['Mozilla/5.0 (Macintosh) mirall/3.16.0 (Nextcloud, macos-24.1.0 ClientArchitecture: arm64 OsArchitecture: arm64)', 'desktop', 'macos', null],
			['Mozilla/5.0 (Windows) mirall/3.13.2stable-Win64 (build 20240723) (Nextcloud, windows-10.0.19045 ClientArchitecture: x86_64 OsArchitecture: x86_64)', 'desktop', 'windows', null],
			['Mozilla/5.0 (Linux) mirall/3.7.3 (Nextcloud, debian-6.1.0 ClientArchitecture: x86_64 OsArchitecture: x86_64)', 'desktop', 'linux', null],
			['android-windows (Desktop Client - Linux)', 'desktop', 'linux', null],
			['MacBook-Pro.local (Desktop Client - Macintosh)', 'desktop', 'macos', null],
			['Mozilla/5.0 (Android) Nextcloud-android/3.30.0', 'android', 'android', null],
			['Mozilla/5.0 (iOS) Nextcloud-iOS/6.2.0', 'ios', 'ios', null],
			['Mozilla/5.0 (Android) Nextcloud-Talk v20.1.0', 'talk', 'android', null],
			['Mozilla/5.0 (Android) Nextcloud Talk v23.0.0', 'talk', 'android', null],
			['Mozilla/5.0 (iOS) Nextcloud-Talk v20.1.0', 'talk', 'ios', null],
			['Some iPad (Nextcloud Talk)', 'talk', 'ios', null],
			['somehost (Nextcloud Talk - macOS)', 'talk', 'macos', null],
			// Nextcloud apps, names from older versions
			['Samsung SM-G991B (Android)', 'android', 'android', null],
			['iPhone von Max (Nextcloud iOS)', 'ios', 'ios', null],
			['Nextcloud/6.0.0 (it.twsweb.Nextcloud; build:1; iOS 17.5.0) Alamofire/5.9.1', 'ios', 'ios', null],
			['iPhone (Nextcloud Talk', 'talk', 'ios', null],
			['Samsung SM-G991B (Nextcloud Talk)', 'talk', 'android', null],
			['my-pc (Talk Desktop Client - Windows)', 'talk', 'windows', null],
			['DAVx5', 'dav', 'android', null],
			['DAVx5/4.2.5-ose (2022/09/02; dav4jvm; okhttp/4.10.0) Android/13', 'dav', 'android', null],
			// Calendar and contacts
			['DAVx5/4.4.5-ose (at.bitfire.davdroid)', 'dav', 'android', null],
			['Mozilla/5.0 (X11; Linux x86_64; rv:128.0) Gecko/20100101 Thunderbird/128.5.0', 'dav', 'linux', null],
			['iOS/17.5 (21F79) accountsd/1.0', 'dav', 'ios', null],
			['macOS/14.5 (23F79) dataaccessd/1.0', 'dav', 'macos', null],
			['macOS/14.5 (23F79) AddressBookCore/2609.500.91', 'dav', 'macos', null],
			['Mac+OS+X/10.15.7 (19H2) CalendarAgent/930.5.1', 'dav', 'macos', null],
			['CalDavSynchronizer/4.4', 'dav', 'windows', null],
			['Evolution/3.52.3', 'dav', 'linux', null],
			// Browsers
			['Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0', 'browser', 'windows', 'firefox'],
			['Mozilla/5.0 (Android 14; Mobile; rv:133.0) Gecko/133.0 Firefox/133.0', 'browser', 'android', 'firefox'],
			['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', 'browser', 'linux', 'chrome'],
			['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36', 'browser', 'android', 'chrome'],
			['Mozilla/5.0 (Linux; Android 13; SM-G991B Build/TP1A.220624.014; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0.6778.39 Mobile Safari/537.36', 'browser', 'android', 'chrome'],
			['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0', 'browser', 'windows', 'edge'],
			['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0', 'browser', 'macos', 'edge'],
			['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 OPR/116.0.0.0', 'browser', 'macos', 'other'],
			['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/27.0 Chrome/125.0.0.0 Mobile Safari/537.36', 'browser', 'android', 'other'],
			['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15', 'browser', 'macos', 'safari'],
			['Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1', 'browser', 'ios', 'safari'],
			['Mozilla/5.0 (iPhone; CPU iPhone OS 17_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/131.0.6778.73 Mobile/15E148 Safari/604.1', 'browser', 'ios', 'chrome'],
			['Mozilla/5.0 (iPhone; CPU iPhone OS 17_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) FxiOS/133.0 Mobile/15E148 Safari/605.1.15', 'browser', 'ios', 'firefox'],
			['Mozilla/5.0 (iPhone; CPU iPhone OS 17_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 EdgiOS/131.0.2903.68 Mobile/15E148 Safari/605.1.15', 'browser', 'ios', 'edge'],
			['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15', 'browser', 'linux', 'other'],
			// Cut off right after the "V" of "Version/4.0"
			['Mozilla/5.0 (Linux; Android 13; ' . str_repeat('x', 42) . '; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0.6778.39 Mobile Safari/537.36', 'browser', 'android', 'chrome'],
			['Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', 'browser', 'linux', 'chrome'],
			['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15 Ddg/18.1', 'browser', 'macos', 'other'],
			['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/70.0.3538.102 Safari/537.36 Edge/18.19042', 'browser', 'windows', 'edge'],
			['Microsoft-WebDAV-MiniRedir/10.0.19045', 'other', 'windows', null],
			['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1.1 Safari/605.1.15 Ddg/18.1.1', 'browser', 'macos', 'other'],
			['Mozilla/5.0 (Linux; HarmonyOS; LIO-AN00) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/99.0 Mobile Safari/537.36', 'browser', 'android', 'chrome'],
			['WebDAVFS/3.0.0 (03008000) Darwin/23.5.0 (x86_64)', 'other', 'macos', null],
			['Mein Mac', 'other', 'macos', null],
			['Klimacomputer', 'other', 'unknown', null],
			['Tripod-PC', 'other', 'unknown', null],
			['Microsoft Outlook Kalender', 'other', 'unknown', null],
			['DAVx⁵', 'dav', 'android', null],
			['Mozilla/5.0 (iPad; CPU OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 DuckDuckGo/7 Safari/605.1.15', 'browser', 'ios', 'other'],
			['Mozilla/5.0 (Linux; Android 12; HUAWEI P30 lite New Edition Build/HUAWEIMAR-LX1B; HMSCore 6.13.0.302; GMSCore 24.02) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/99.0 Mobile Safari/537.36', 'browser', 'android', 'other'],
			// Named by Nextcloud
			['QR Code login', 'qrcode', 'unknown', null],
			['QR-Code-Anmeldung', 'qrcode', 'unknown', null],
			['Přihlášení QR kódem', 'qrcode', 'unknown', null],
			['QRコードログイン', 'qrcode', 'unknown', null],
			// Anything else
			['My Windows laptop', 'other', 'windows', null],
			['Mozilla/5.0 (iOS) Nextcloud Notes/5.0.0', 'other', 'ios', null],
			['Mozilla/5.0 (Windows) Nextcloud-Outlook v2.0.0', 'other', 'windows', null],
			['iphone von max', 'other', 'ios', null],
			['android handy', 'other', 'android', null],
			['windows pc', 'other', 'windows', null],
			['linux', 'other', 'linux', null],
			['MacBook Pro', 'other', 'macos', null],
			['My laptop', 'other', 'unknown', null],
			['curl/8.5.0', 'other', 'unknown', null],
			['unknown browser', 'other', 'unknown', null],
			['', 'other', 'unknown', null],
		];

		$classifier = new ClientClassifier();
		foreach ($cases as [$name, $app, $system, $browser]) {
			$this->assertSame(
				['app' => $app, 'system' => $system, 'browser' => $browser],
				$classifier->classify(self::stored($name), $app === 'browser'),
				self::stored($name)
			);
			$this->assertContains($app, ClientClassifier::APPS);
			$this->assertContains($system, ClientClassifier::SYSTEMS);
			if ($browser !== null) {
				$this->assertContains($browser, ClientClassifier::BROWSERS);
			}
		}
	}

	public function testOnlyProgramNamesAreShown(): void {
		$cases = [
			'Max-PC (Desktop Client - Windows)' => '… (Desktop Client - Windows)',
			'my-pc (Talk Desktop Client - Windows)' => '… (Talk Desktop Client - Windows)',
			'my-pc (Nextcloud Talk - macOS)' => '… (Nextcloud Talk - macOS)',
			'iPhone von Max (Nextcloud iOS)' => '… (Nextcloud iOS)',
			'iPhone von Max (Nextcloud Talk' => '… (Nextcloud Talk',
			'Samsung SM-G991B (Android)' => '… (Android)',
			'Mozilla/5.0 (Android) Nextcloud-android/3.30.0' => 'Nextcloud-android',
			'Mozilla/5.0 (Android) Nextcloud Talk v23.0.0' => 'Nextcloud Talk',
			'Mozilla/5.0 (iOS) Nextcloud Notes/5.0.0' => 'Nextcloud Notes',
			'Mozilla/5.0 (Windows) mirall/3.13.2stable-Win64 (build 20240723) (Nextcloud, windows-10.0.19045)' => 'mirall',
			'Mozilla/5.0 (X11; Ubuntu; Linux x86_64; rv:109.0) Gecko/20100101 Firefox/115.0' => 'Gecko Firefox',
			'Mozilla/5.0 (Linux; Android 11; moto g(9) plus Build/RPA31.Q2-58-17; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0.6778.39' => 'AppleWebKit',
			'Mozilla/5.0 (Linux; HarmonyOS; LIO-AN00) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/99.0 Mobile Safari/537.36' => 'AppleWebKit Chrome Safari',
			'Mozilla/5.0 (x) Eva Meier' => null,
			'Mozilla/5.0 (Linux; Android 13; ' . str_repeat('SM-G991B ', 15) => null,
			'DAVx5/4.4.5-ose (at.bitfire.davdroid)' => 'DAVx5',
			'iOS/17.5 (21F79) accountsd/1.0' => 'iOS accountsd',
			'NewClient/1.2.3 (Something)' => 'NewClient',
			'Microsoft Office/16.0 (Windows NT 10.0; Microsoft Outlook 16.0)' => 'Microsoft Office',
			'eM Client/9.2.2093.0' => 'eM Client',
			'DAVx⁵' => 'DAVx⁵',
			'QR-Code-Anmeldung' => 'QR Code login',
			'unknown browser' => 'unknown browser',
			// The member may have typed these
			'NewClient/1.2 Handy von Eva' => 'NewClient',
			'Max' => null,
			'iPhone von Max' => null,
			'Handy (Max Muster)' => null,
			'Laptop (Nextcloud Max Muster)' => null,
			'Handy (Talk Eva)' => null,
			'iPhone (Max Nextcloud)' => null,
			'Outlook (Client Buchhaltung Meier)' => null,
			'PC (Desktop Client - Meier)' => null,
			'Meier/2 Handy von Eva Meier' => null,
			'Max.Muster/1' => null,
			'' => null,
		];

		$classifier = new ClientClassifier();
		foreach ($cases as $name => $expected) {
			$this->assertSame($expected, $classifier->anonymize(self::stored($name)), $name);
		}
	}
}
