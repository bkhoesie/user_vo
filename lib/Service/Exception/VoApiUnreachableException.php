<?php
declare(strict_types=1);

namespace OCA\UserVO\Service\Exception;

/**
 * VO could not be reached at all (DNS, connect, timeout): unlike a bad answer,
 * this says nothing about the request's content, so it is safe to treat as
 * VO-wide.
 */
class VoApiUnreachableException extends VoApiUnavailableException {
}
