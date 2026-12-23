<?php
declare(strict_types=1);

namespace OCA\UserVO\Service\Exception;

/**
 * The request never reached VO (DNS, connection refused or timed out, TLS):
 * unlike a failure after sending, this can't depend on the request's
 * content, so it is safe to treat as VO-wide.
 */
class VoApiUnreachableException extends VoApiUnavailableException {
}
