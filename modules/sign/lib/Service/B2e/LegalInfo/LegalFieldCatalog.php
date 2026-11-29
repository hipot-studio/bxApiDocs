<?php

namespace Bitrix\Sign\Service\B2e\LegalInfo;

use Bitrix\Main\Loader;
use Bitrix\Sign\Config;
use Bitrix\Sign\Item\B2e\LegalInfo\LegalFieldDescriptor;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\Document\FieldService;
use Bitrix\Sign\Service\Document\Placeholder\Strategy\UserFieldsPlaceholderCollectorStrategy;
use Bitrix\Sign\Service\Placeholder\FieldAlias\AliasContext;
use Bitrix\Sign\Service\Placeholder\FieldAlias\FieldAliasService;
use Bitrix\Sign\Service\Providers\LegalInfoProvider;
use Bitrix\Sign\Service\Providers\ProfileProvider;
use Bitrix\Sign\Type\B2e\LegalInfo\ValueFormat;
use Bitrix\Sign\Type\BlockParty;
use Bitrix\Sign\Type\FieldType;

/**
 * Legal fields of the portal in the order of the fields list of the template editor, with the names
 * of their placeholders spelled the way that list spells them.
 */
final class LegalFieldCatalog
{
	/** Shape of a code of a legal field in a request: the codes of user fields of the portal. */
	public const FIELD_CODE_PATTERN = '/\AUF_[A-Z0-9_]{1,47}\z/';
	public const MAX_WRITTEN_FIELD_COUNT = 50;

	private const FORMAT_BY_CONTRACT_TYPE = [
		FieldType::SNILS => ValueFormat::SNILS,
		FieldType::INN => ValueFormat::INN,
	];

	private const FORMAT_BY_USER_TYPE = [
		FieldType::SNILS => ValueFormat::SNILS,
		FieldType::STRING => ValueFormat::STRING,
		FieldType::DATE => ValueFormat::DATE,
		FieldType::ADDRESS => ValueFormat::ADDRESS,
		FieldType::URL => ValueFormat::URL,
		FieldType::ENUMERATION => ValueFormat::ENUMERATION,
	];

	private readonly LegalInfoProvider $legalInfoProvider;
	private readonly ProfileProvider $profileProvider;
	private readonly FieldService $fieldService;
	private readonly FieldAliasService $fieldAliasService;
	private readonly Config\Storage $config;
	private readonly UserFieldsPlaceholderCollectorStrategy $placeholderStrategy;

	/** @var list<LegalFieldDescriptor>|null */
	private ?array $descriptors = null;
	private bool $isAliasFilterDisabled = false;

	public function __construct(
		?LegalInfoProvider $legalInfoProvider = null,
		?ProfileProvider $profileProvider = null,
		?FieldService $fieldService = null,
		?FieldAliasService $fieldAliasService = null,
		?Config\Storage $config = null,
	)
	{
		$container = Container::instance();
		$this->legalInfoProvider = $legalInfoProvider ?? $container->getLegalInfoProvider();
		$this->profileProvider = $profileProvider ?? $container->getServiceProfileProvider();
		$this->fieldService = $fieldService ?? $container->getDocumentFieldService();
		$this->fieldAliasService = $fieldAliasService ?? $container->getFieldAliasService();
		$this->config = $config ?? Config\Storage::instance();
		$this->placeholderStrategy = new UserFieldsPlaceholderCollectorStrategy(
			$this->fieldService,
			$this->profileProvider,
		);
	}

	/**
	 * @return list<LegalFieldDescriptor>
	 */
	public function list(): array
	{
		if ($this->descriptors !== null)
		{
			return $this->descriptors;
		}

		$this->isAliasFilterDisabled = $this->config->isPlaceholderVerifiedAliasFilterDisabled();
		$userFields = $this->legalInfoProvider->getUserFields();
		$fieldsMap = $this->legalInfoProvider->getFieldsMap();
		$selectorFields = $this->legalInfoProvider->getFieldsForSelector();
		$profileDescriptions = $this->profileProvider->getDescriptionsByFieldNames(
			array_map(static fn(array $field): string => (string)($field['name'] ?? ''), $selectorFields),
		);

		$descriptors = [];
		foreach ($selectorFields as $selectorField)
		{
			$code = (string)($selectorField['name'] ?? '');
			if ($code === '')
			{
				continue;
			}

			$descriptors[] = $this->createDescriptor(
				$code,
				$selectorField,
				$userFields[$code] ?? null,
				$fieldsMap[$code]['items'] ?? null,
				(string)($profileDescriptions[$code]['type'] ?? ''),
			);
		}

		return $this->descriptors = $descriptors;
	}

	public function getByCode(string $code): ?LegalFieldDescriptor
	{
		foreach ($this->list() as $descriptor)
		{
			if ($descriptor->code === $code)
			{
				return $descriptor;
			}
		}

		return null;
	}

	private function createDescriptor(
		string $code,
		array $selectorField,
		?array $userField,
		?array $enumItems,
		string $profileType,
	): LegalFieldDescriptor
	{
		$rawType = (string)($selectorField['type'] ?? '');
		$format = $this->resolveFormat($code, $rawType);
		$placeholderType = $this->resolvePlaceholderType($code, $profileType);

		return new LegalFieldDescriptor(
			code: $code,
			format: $format,
			rawType: $rawType,
			caption: (string)($selectorField['caption'] ?? ''),
			writable: $this->isWritable($format, $userField),
			signerPlaceholder: $this->createPlaceholder($code, $placeholderType, BlockParty::LAST_PARTY),
			assigneePlaceholder: $this->createPlaceholder($code, $placeholderType, BlockParty::NOT_LAST_PARTY),
			options: $format === ValueFormat::ENUMERATION ? $this->normalizeOptions($enumItems ?? []) : null,
		);
	}

	private function resolveFormat(string $code, string $rawType): ?ValueFormat
	{
		if ($code === LegalInfoProvider::VIRTUAL_FULL_NAME_FIELD)
		{
			return ValueFormat::FULL_NAME;
		}

		$contractType = LegalInfoProvider::CONTRACT_FIELD_TYPES[$code] ?? null;
		if ($contractType !== null && isset(self::FORMAT_BY_CONTRACT_TYPE[$contractType]))
		{
			return self::FORMAT_BY_CONTRACT_TYPE[$contractType];
		}

		return self::FORMAT_BY_USER_TYPE[$rawType] ?? null;
	}

	private function isWritable(?ValueFormat $format, ?array $userField): bool
	{
		if ($format === null || $format === ValueFormat::FULL_NAME || $userField === null)
		{
			return false;
		}

		if (($userField['MULTIPLE'] ?? 'N') === 'Y' || ($userField['EDIT_IN_LIST'] ?? 'Y') === 'N')
		{
			return false;
		}

		if ($format === ValueFormat::ADDRESS)
		{
			return Loader::includeModule('fileman') && Loader::includeModule('location');
		}

		return true;
	}

	/**
	 * The type the placeholder name carries, taken from the source the placeholder list of the
	 * template editor takes it from: the type of the profile field description.
	 */
	private function resolvePlaceholderType(string $code, string $profileType): string
	{
		return $this->fieldService->resolveProfileFieldType($code, $profileType);
	}

	private function createPlaceholder(string $code, string $placeholderType, int $party): ?string
	{
		$fieldName = $this->placeholderStrategy->create($code, $placeholderType, $party);
		$context = AliasContext::empty()->withParty($party);

		if ($this->isAliasFilterDisabled)
		{
			return $this->fieldAliasService->toAlias($fieldName, $context) ?? $fieldName;
		}

		return $this->fieldAliasService->toVerifiedAlias($fieldName, $context);
	}

	/**
	 * @return list<array{id: int, value: string}>
	 */
	private function normalizeOptions(array $enumItems): array
	{
		$options = [];
		foreach ($enumItems as $item)
		{
			$options[] = [
				'id' => (int)($item['id'] ?? 0),
				'value' => (string)($item['value'] ?? ''),
			];
		}

		return $options;
	}
}
