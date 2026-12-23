<?php

declare(strict_types=1);

namespace Seadanse\Http;

/** Thrown by a transport when the time limit of a request has passed. */
final class TimeoutException extends \RuntimeException
{
}
