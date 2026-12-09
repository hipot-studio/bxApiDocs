<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateChange;

use Bitrix\Bizproc\Internal\Service\Container;
use Bitrix\Bizproc\Public\Activity\Interface\DocumentFieldsPropertyProvider;
use Bitrix\Bizproc\Public\Entity\Document\DocumentComplexType;

final class DocumentFieldSettings
{
	/** @var array<string, array> */
	private array $documentFields = [];

	public function __construct(private readonly array $templateDocumentType)
	{}

	public function hostDocumentType(array $hostActivity): array
	{
		$type = $hostActivity['Type'] ?? null;
		$properties = $hostActivity['Properties'] ?? null;
		$publishedType = is_string($type)
			? Container::instance()
				->getComplexActivityService()
				->getPublishedDocumentTypeForNode($type, is_array($properties) ? $properties : [])
			: null
		;

		return $publishedType ?? $this->templateDocumentType;
	}

	/**
	 * @return list<string>
	 */
	public function properties(array $activity, array $documentType): array
	{
		return array_keys($this->readDeclaration($activity, $documentType));
	}

	/**
	 * @return array<string, array{title: string, value: mixed}>
	 */
	public function read(array $activity, string $prefix, array $documentType): array
	{
		$properties = is_array($activity['Properties'] ?? null) ? $activity['Properties'] : [];

		$settings = [];
		foreach ($this->readDeclaration($activity, $documentType) as $property => $fieldsDocumentType)
		{
			$values = $properties[$property] ?? null;
			if (!is_array($values))
			{
				continue;
			}

			$fields = $this->readDocumentFields($fieldsDocumentType->toArray());
			foreach ($values as $code => $value)
			{
				$settings[$prefix . $property . '.' . $code] = [
					'title' => self::readFieldTitle($fields, (string)$code),
					'value' => $value,
				];
			}
		}

		return $settings;
	}

	/**
	 * @return array<string, DocumentComplexType>
	 */
	private function readDeclaration(array $activity, array $documentType): array
	{
		$type = $activity['Type'] ?? null;
		if (!is_string($type))
		{
			return [];
		}

		try
		{
			if (!\CBPRuntime::getRuntime()->includeActivityFile($type))
			{
				return [];
			}

			$className = 'CBP' . (str_starts_with($type, 'CBP') ? substr($type, 3) : $type);
			if (!is_subclass_of($className, DocumentFieldsPropertyProvider::class))
			{
				return [];
			}

			return $className::getDocumentFieldsProperties(new DocumentComplexType(...array_values($documentType)));
		}
		catch (\Throwable)
		{
			return [];
		}
	}

	private function readDocumentFields(array $documentType): array
	{
		return $this->documentFields[implode('@', $documentType)] ??= self::readDocumentFieldsOnce($documentType);
	}

	private static function readDocumentFieldsOnce(array $documentType): array
	{
		try
		{
			$fields = \CBPRuntime::getRuntime()->getDocumentService()->getDocumentFields($documentType);
		}
		catch (\Throwable)
		{
			return [];
		}

		return is_array($fields) ? $fields : [];
	}

	private static function readFieldTitle(array $fields, string $code): string
	{
		$title = $fields[$code]['Name'] ?? null;

		return is_string($title) && !\CBPHelper::isEmptyValue($title) ? $title : $code;
	}
}
