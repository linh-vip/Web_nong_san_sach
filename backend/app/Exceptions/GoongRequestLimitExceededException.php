<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

class GoongRequestLimitExceededException extends TooManyRequestsHttpException
{
}
