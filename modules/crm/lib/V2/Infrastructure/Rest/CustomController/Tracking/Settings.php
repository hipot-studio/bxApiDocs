<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\CustomController\Tracking;

use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Tracking\TrackingSettingsDto;
use Bitrix\Crm\V2\Internal\Entity\Tracking\TrackingSettings;
use Bitrix\Crm\V2\Internal\Service\Tracking\TrackingAccess;
use Bitrix\Crm\V2\Internal\Service\Tracking\TrackingSettingsService;
use Bitrix\Main\Request;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Interaction\Request\AddRequest;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;

/**
 * `crm.tracking.settings.*`: the settings of the end-to-end analytics, read and written as a whole resource.
 *
 * A write takes the passed fields alone and answers every setting. A field of the orders passed as null is a reset,
 * not a field left out, so the passed fields are told by the keys of the input rather than by the DTO, which loses
 * the difference. Every action asks the rights before it reads the input; the refusals reach the client through
 * {@see TranslatesTrackingRefusals}.
 *
 * The end-to-end analytics has no public API yet, so the actions call `V2\Internal` directly, as {@see Trace}
 * does.
 */
#[DtoType(TrackingSettingsDto::class)]
final class Settings extends RestController
{
	use TranslatesTrackingRefusals;

	/** The group the fields of the DTO are editable in, named by the action, see {@see TrackingSettingsDto}. */
	private const WRITE_GROUP = 'set';
	/** The fields of the DTO and the changes of the service they stand for. */
	private const CHANGES_OF_FIELDS = [
		'attributionWindow' => TrackingSettingsService::CHANGE_ATTRIBUTION_WINDOW,
		'isOfflineAttributionUsed' => TrackingSettingsService::CHANGE_IS_OFFLINE_ATTRIBUTION_USED,
		'isSocialRefDomainUsed' => TrackingSettingsService::CHANGE_IS_SOCIAL_REF_DOMAIN_USED,
		'orderFieldCode' => TrackingSettingsService::CHANGE_ORDER_FIELD_CODE,
	];

	public function __construct(
		?Request $request = null,
		private readonly TrackingAccess $access = new TrackingAccess(),
		private readonly TrackingSettingsService $service = new TrackingSettingsService(),
	)
	{
		parent::__construct($request);
	}

	public function getAction(): GetResponse
	{
		$userId = $this->getUserId();

		$settings = $this->runTracking(0, function () use ($userId): TrackingSettings {
			$this->access->assertCanRead($userId);

			return $this->service->get($userId);
		});

		return new GetResponse(self::toDto($settings));
	}

	/**
	 * The passed settings; the rest is kept. The answer is every setting, an unchanged one included.
	 */
	public function setAction(AddRequest $request): GetResponse
	{
		$userId = $this->getUserId();

		$settings = $this->runTracking(0, function () use ($userId, $request): TrackingSettings {
			$this->access->assertCanModify($userId);
			/** @var TrackingSettingsDto $dto */
			$dto = $request->fields->convertToDto(self::WRITE_GROUP);

			return $this->service->set($userId, self::changesOf($dto, $request->fields->getItems()));
		});

		return new GetResponse(self::toDto($settings));
	}

	private function getUserId(): int
	{
		return (int)$this->getCurrentUser()?->getId();
	}

	/**
	 * @param array<string, mixed> $passed the fields of the input by name, null ones included
	 * @return array<string, mixed> the passed fields, already checked against the DTO, as the changes of the service
	 */
	private static function changesOf(TrackingSettingsDto $dto, array $passed): array
	{
		$changes = [];
		foreach (self::CHANGES_OF_FIELDS as $field => $change)
		{
			if (array_key_exists($field, $passed))
			{
				$changes[$change] = $dto->{$field};
			}
		}

		return $changes;
	}

	private static function toDto(TrackingSettings $settings): TrackingSettingsDto
	{
		$dto = new TrackingSettingsDto();
		$dto->attributionWindow = $settings->attributionWindow;
		$dto->isOfflineAttributionUsed = $settings->isOfflineAttributionUsed;
		$dto->isSocialRefDomainUsed = $settings->isSocialRefDomainUsed;
		$dto->orderFieldCode = $settings->orderFieldCode;

		return $dto;
	}
}
