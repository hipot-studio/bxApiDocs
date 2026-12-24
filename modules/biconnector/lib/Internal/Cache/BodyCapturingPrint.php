<?php
namespace Bitrix\BIConnector\Internal\Cache;

use Bitrix\BIConnector\Services\MicrosoftPowerBI;
use Bitrix\Main\Result;

/**
 * Runs a print of the service with the body capture attached and always detaches it afterwards.
 * The capture is fed by the service itself, so no output buffer handler is active while the answer
 * is printed: a fatal error raised inside such a handler would be reported as an output buffering
 * error and hide the original cause.
 */
final class BodyCapturingPrint
{
	/**
	 * @param MicrosoftPowerBI $service Service that prints the answer.
	 * @param BodyCapture $capture Capture that receives a copy of the printed answer.
	 * @param \Closure(): Result $print Print of the answer by the service.
	 *
	 * @return Result Result of the print.
	 */
	public static function run(MicrosoftPowerBI $service, BodyCapture $capture, \Closure $print): Result
	{
		$service->setBodyCapture($capture);
		try
		{
			return $print();
		}
		finally
		{
			$service->setBodyCapture(null);
		}
	}
}
