<?php
declare(strict_types=1);

namespace Bitrix\Disk\Public\Command;

use Bitrix\Disk\Document\Models\DocumentService;
use Bitrix\Disk\Document\Models\DocumentSessionTable;
use Bitrix\Disk\Document\OnlyOffice\Cloud\Registration;
use Bitrix\Disk\Document\OnlyOffice\Configuration;
use Bitrix\Disk\Document\Vibeoffice\Box\AutoConnectJournal;
use Bitrix\Disk\Document\Vibeoffice\Box\ConnectionGuard;
use Bitrix\Disk\Document\Vibeoffice\Configuration as VibeofficeConfiguration;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Disk\UserConfiguration;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Throwable;

class UnregisterCloudClientCommandHandler
{
	private const LOG_TEXT_LIMIT = 1000;

	/**
	 * @param UnregisterCloudClientCommand $command
	 * @return array<int, Error>
	 */
	public function __invoke(UnregisterCloudClientCommand $command): array
	{
		$result = (new ConnectionGuard())->withLock(
			fn (): Result => (new Result())->addErrors($this->unregister()),
		);

		return $result->getErrors();
	}

	/**
	 * @return array<int, Error>
	 */
	private function unregister(): array
	{
		$configuration = new Configuration();
		$cloudRegistrationData = $configuration->getStoredCloudRegistrationData();

		if (!is_array($cloudRegistrationData))
		{
			AutoConnectJournal::disable();
			return [];
		}

		$serviceUrl = $cloudRegistrationData['serverHost'];
		$cloudRegistration = new Registration($serviceUrl);
		$unregisterPortalResult = $cloudRegistration->unregisterPortal();

		// The portal is disconnected locally even if the proxy fails or no longer knows the client
		// (e.g. after the license key change), otherwise the admin can neither disconnect nor register again.
		// A managed Vibeoffice box shares the registration: a transport failure keeps it, the admin retries later.
		if (!$unregisterPortalResult->isSuccess())
		{
			$keep = !$cloudRegistration->isLastAnswerFromCloud()
				&& (new VibeofficeConfiguration())->getManagedState() !== null
			;
			$this->logCloudFailure($unregisterPortalResult, $keep);
			if ($keep)
			{
				return $unregisterPortalResult->getErrors();
			}
		}

		$configuration->resetCloudRegistration();
		UserConfiguration::resetDocumentServiceForAllUsers();
		DocumentSessionTable::deleteByService(DocumentService::OnlyOffice);
		AutoConnectJournal::disable();

		return [];
	}

	/** A broken logger must not stop the local disconnection; the proxy answer may carry control characters. */
	private function logCloudFailure(Result $result, bool $registrationKept): void
	{
		try
		{
			$errors = array_map(
				static fn (Error $error): array => [
					'code' => self::sanitize((string)$error->getCode()),
					'message' => self::sanitize($error->getMessage()),
				],
				$result->getErrors(),
			);
			LoggerFactory::create('b24documents', feature: 'b24documents')->warning(
				$registrationKept
					? 'Cloud unregistration failed, the registration shared with Vibeoffice is kept: {errors}'
					: 'Cloud unregistration failed, the local registration is reset anyway: {errors}',
				['errors' => json_encode($errors, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)],
			);
		}
		catch (Throwable)
		{
			// Logging is best effort here.
		}
	}

	private static function sanitize(string $text): string
	{
		return mb_substr((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text), 0, self::LOG_TEXT_LIMIT);
	}
}
