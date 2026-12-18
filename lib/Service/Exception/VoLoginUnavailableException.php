<?php
declare(strict_types=1);

namespace OCA\UserVO\Service\Exception;

/**
 * Thrown by the login check when VereinOnline gave no definitive answer
 * (unreachable, HTTP error, unexpected response). Returning false instead
 * would make Nextcloud mark app-password tokens invalid for good; an
 * exception leaves them intact (WebDAV answers 503, clients retry later).
 */
class VoLoginUnavailableException extends \Exception {
}
