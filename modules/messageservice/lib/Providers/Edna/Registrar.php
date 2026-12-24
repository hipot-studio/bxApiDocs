<?php

namespace Bitrix\MessageService\Providers\Edna;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\MessageService\Providers\Constants\InternalOption;
use Bitrix\MessageService\Providers\Edna\EdnaRu;
use Bitrix\MessageService\Providers;
use Bitrix\MessageService\Providers\CallbackAuth;
use Bitrix\MessageService\Providers\Edna;
use Bitrix\MessageService\Sender\Traits\RussianProvider;

abstract class Registrar extends Providers\Base\Registrar implements Providers\SupportChecker
{

	use RussianProvider { RussianProvider::isSupported as isRussianRegion; }

	protected EdnaRu $utils;
	protected string $channelType = '';

	abstract protected function getCallbackTypeList(): array;

	public function __construct(string $providerId, Providers\OptionManager $optionManager, EdnaRu $utils)
	{
		parent::__construct($providerId, $optionManager);

		$this->utils = $utils;
	}

	public function isRegistered(): bool
	{
		return
			!is_null($this->optionManager->getOption(InternalOption::API_KEY))
			&& !is_null($this->optionManager->getOption(InternalOption::SENDER_ID));
	}

	public function register(array $fields): Result
	{
		if (isset($fields['subject_id']))
		{
			$fields[InternalOption::SENDER_ID] = $fields['subject_id'];
		}

		if (!isset($fields[InternalOption::API_KEY], $fields[InternalOption::SENDER_ID]))
		{
			return (new Result())->addError(new Error(Loc::getMessage('MESSAGESERVICE_SENDER_SMS_EDNARU_EMPTY_REQUIRED_FIELDS')));
		}
		$this->optionManager->setOption(InternalOption::API_KEY, (string)$fields[InternalOption::API_KEY]);

		$subjectIdList = [];
		foreach (explode(';', (string)$fields[InternalOption::SENDER_ID]) as $senderId)
		{
			$senderId = trim($senderId);
			if ($senderId !== '')
			{
				$subjectIdList[] = (int)$senderId;
			}
		}
		if (!$this->utils->checkActiveChannelBySubjectIdList($subjectIdList, $this->channelType))
		{
			$this->optionManager->clearOptions();

			return (new Result())->addError(new Error(Loc::getMessage('MESSAGESERVICE_EDNARU_INACTIVE_CHANNEL_ERROR')));
		}

		try
		{
			$callbackUrl = $this->getCallbackUrl();
		}
		catch (CallbackAuth\HostNotConfiguredException $exception)
		{
			$this->optionManager->clearOptions();

			return (new Result())->addError(new Error($exception->getMessage()));
		}

		foreach ($subjectIdList as $subjectId)
		{
			$setCallbackResult = $this->utils->setCallback(
				$callbackUrl,
				$this->getCallbackTypeList(),
				$subjectId
			);
			if (!$setCallbackResult->isSuccess())
			{
				$this->optionManager->clearOptions();

				$errorData = $setCallbackResult->getData();

				if (isset($errorData['detail']))
				{
					return (new Result())->addError(new Error($errorData['detail']));
				}

				return $setCallbackResult;
			}
		}

		$this->optionManager->setOption(InternalOption::SENDER_ID, $subjectIdList);
		$this->optionManager->setOption(InternalOption::MIGRATED_TO_STANDART_SETTING_NAMES, 'Y');

		return new Result();
	}

	/**
	 * @return array{api_key: string, sender_id: array}
	 */
	public function getOwnerInfo(): array
	{
		return [
			InternalOption::API_KEY => $this->optionManager->getOption(InternalOption::API_KEY),
			InternalOption::SENDER_ID => $this->optionManager->getOption(InternalOption::SENDER_ID),
		];
	}

	public function isSupported(): bool
	{
		return self::isRussianRegion();
	}

	public function canUse(): bool
	{
		return ($this->isRegistered() && $this->isConfirmed());
	}

	public function getExternalManageUrl(): string
	{
		if (RegionHelper::isInternational())
		{
			return 'https://app.edna.io/';
		}

		return 'https://app.edna.ru/';
	}

	public function resetCallback(): Result
	{
		\Bitrix\MessageService\Providers\Edna\WhatsApp\Utils::cleanTemplatesCache();

		if (!$this->isRegistered())
		{
			return (new Result())->addError(new Error('It is impossible to reinstall the callback url because the provider is not registered'));
		}

		$fields = $this->getOwnerInfo();

		// A channel disabled on the provider side stays in the saved list, and it must not keep the
		// active ones on the old callback URL: every saved channel is matched against the active list.
		$activeChannelResult = $this->utils->getActiveChannelList($this->channelType);
		$activeSubjectIdList = $activeChannelResult->isSuccess()
			? array_map(
				static fn(array $channel): int => (int)$channel['subjectId'],
				$activeChannelResult->getData()
			)
			: []
		;
		$subjectIdList = array_values(array_intersect(
			$this->normalizeSubjectIdList($fields[InternalOption::SENDER_ID] ?? []),
			$activeSubjectIdList
		));

		if (empty($subjectIdList))
		{
			return (new Result())->addError(new Error(Loc::getMessage('MESSAGESERVICE_EDNARU_INACTIVE_CHANNEL_ERROR')));
		}

		try
		{
			$callbackUrl = $this->getCallbackUrl();
		}
		catch (CallbackAuth\HostNotConfiguredException $exception)
		{
			return (new Result())->addError(new Error($exception->getMessage()));
		}

		$result = new Result();
		foreach ($subjectIdList as $subjectId)
		{
			$setCallbackResult = $this->utils->setCallback(
				$callbackUrl,
				$this->getCallbackTypeList(),
				$subjectId
			);
			if (!$setCallbackResult->isSuccess())
			{
				$errorData = $setCallbackResult->getData();
				$errorMessage = (string)($errorData['detail'] ?? '');
				if ($errorMessage === '')
				{
					$errorMessage = implode('; ', $setCallbackResult->getErrorMessages());
				}
				$result->addError(new Error($errorMessage !== '' ? $errorMessage : 'Callback registration failed'));
			}
		}

		return $result;
	}

	/**
	 * The saved subject ids are an int array in the current format and a ";"-separated string in
	 * the legacy one; both are read so no saved channel is skipped by the re-registration.
	 *
	 * @return int[]
	 */
	private function normalizeSubjectIdList($subjectIdValue): array
	{
		if (is_array($subjectIdValue))
		{
			$subjectIdList = [];
			foreach ($subjectIdValue as $subjectId)
			{
				if (is_numeric($subjectId) && (int)$subjectId > 0)
				{
					$subjectIdList[] = (int)$subjectId;
				}
			}

			return array_values(array_unique($subjectIdList));
		}

		$subjectIdList = [];
		foreach (explode(';', (string)$subjectIdValue) as $subjectId)
		{
			$subjectId = trim($subjectId);
			if ($subjectId !== '' && is_numeric($subjectId) && (int)$subjectId > 0)
			{
				$subjectIdList[] = (int)$subjectId;
			}
		}

		return array_values(array_unique($subjectIdList));
	}
}