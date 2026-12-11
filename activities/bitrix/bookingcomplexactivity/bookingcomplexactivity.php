<?php

declare(strict_types=1);

use Bitrix\Bizproc\Public\Activity\BaseComplexActivity;
use Bitrix\Bizproc\Public\Activity\Interface\FixedDocumentComplexActivity;
use Bitrix\Bizproc\Public\Activity\Interface\NodeFilterAdditionalResultProvider;
use Bitrix\Bizproc\Public\Activity\Interface\NodeFilterMetadataProvider;
use Bitrix\Booking\Integration\BizProc\NodeFilter\DealDocument;
use Bitrix\Booking\Integration\BizProc\NodeFilter\FilterFields;
use Bitrix\Booking\Integration\BizProc\NodeFilter\Resolver;
use Bitrix\Booking\Internals\Integration\Bizproc\BookingDocument;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CBPBookingComplexActivity extends BaseComplexActivity
	implements FixedDocumentComplexActivity, NodeFilterMetadataProvider, NodeFilterAdditionalResultProvider
{
	private const MODULE_ID = 'booking';
	private const NODE_FILTER_ENTITY_KEY = 'BOOKING';

	public static function getDocumentTypeForNodeAction(): array
	{
		return [self::MODULE_ID, BookingDocument::class, 'BOOKING'];
	}

	public static function getNodeFilterMetadata(
		array $contextDocumentType,
		bool $onlyDynamicEntities = false,
	): array
	{
		Loc::loadMessages(__FILE__);

		if (!Loader::includeModule(self::MODULE_ID))
		{
			return [
				'entityTypeOptions' => [],
				'filterFieldsMap' => [],
				'documentTypeMap' => [],
			];
		}

		$documentType = static::getDocumentTypeForNodeAction();

		return [
			'entityTypeOptions' => [
				self::NODE_FILTER_ENTITY_KEY => Loc::getMessage('BOOKING_BCA_NODE_FILTER_ENTITY_BOOKING') ?? '',
			],
			'filterFieldsMap' => [
				self::NODE_FILTER_ENTITY_KEY => FilterFields::forDocumentType($documentType),
			],
			'documentTypeMap' => [
				self::NODE_FILTER_ENTITY_KEY => $documentType,
			],
		];
	}

	public static function getNodeFilterAdditionalResults(): array
	{
		Loc::loadMessages(__FILE__);

		if (!Loader::includeModule(self::MODULE_ID))
		{
			return [];
		}

		$dealDocumentType = DealDocument::getDocumentType();
		if ($dealDocumentType === null)
		{
			return [];
		}

		return [
			Resolver::ADDITIONAL_RESULT_DEAL => [
				'Name' => Loc::getMessage('BOOKING_BCA_NODE_FILTER_RESULT_DEAL') ?? '',
				'Default' => $dealDocumentType,
			],
		];
	}
}
