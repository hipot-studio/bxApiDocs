<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Exception;

use Bitrix\Rest\V3\Exception\SkipWriteToLogException;

final class ExpectedRestException extends SignRestException implements SkipWriteToLogException
{
}
