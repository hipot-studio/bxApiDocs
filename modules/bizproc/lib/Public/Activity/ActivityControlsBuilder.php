<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity;

use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\BaseType\EntitySelector;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingDeclarations;
use Bitrix\Bizproc\Internal\Entity\DocumentField\EntitySelectorConfigBuilder;
use Bitrix\Bizproc\Internal\Service\User\UserValuePrinter;
use Bitrix\Bizproc\Public\Activity\Service\RequiredSettingsService;
use Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockFieldAdapter;
use Bitrix\Main\Localization\Loc;
use Closure;
use Bitrix\Bizproc\Internal\Integration\Tasks\DocumentFieldTypes\ProjectType;

class ActivityControlsBuilder
{
	/**
	 * The key of `Settings` by which an entityselector property keeps the selector the server draws: its consumer
	 * reaches that selector, so the control gets no meta.entitySelectorItems and the client never converts it.
	 */
	public const KEEP_SERVER_RENDERING_SETTING = 'keepServerRendering';

	protected Configurator $configurator;
	protected array $activity;
	private ActivityControlsProjectContext $projectContext;
	private ?array $printDocumentType = null;
	private ?array $entitySelectorDocumentType = null;
	private ?RequiredSettingsService $requiredSettingsService = null;

	public function __construct(
		Configurator $configurator,
		array $activity,
		?ActivityControlsProjectContext $projectContext = null,
	)
	{
		$this->configurator = $configurator;
		$this->activity = $activity;
		$this->projectContext = $projectContext ?? new ActivityControlsProjectContext();
	}

	/**
	 * A copy of the builder whose user controls get the printable string of their value by the document type of
	 * the form. Without the call they get none.
	 */
	public function withUserPrintables(array $documentType): static
	{
		$builder = clone $this;
		$builder->printDocumentType = $documentType;

		return $builder;
	}

	/**
	 * A copy of the builder whose entityselector controls get in meta.entitySelectorItems the selected items with
	 * the titles the server rendering shows. Without the call, for a control the client leaves to the server
	 * rendering, or when the items fail to load, the key is absent.
	 */
	public function withEntitySelectorItems(array $documentType): static
	{
		$builder = clone $this;
		$builder->entitySelectorDocumentType = $documentType;

		return $builder;
	}

	public static function hasProjectControls(array $propertiesMap): bool
	{
		foreach ($propertiesMap as $property)
		{
			if (!is_array($property))
			{
				continue;
			}

			if (self::isProjectControl($property))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @return ActivityControlDto[]
	 */
	public function build(): array
	{
		$defaultControls = $this->buildDefaultControls();
		$propertyControls = $this->buildPropertyControls();

		return array_merge($defaultControls, $propertyControls);
	}

	protected function buildDefaultControls(): array
	{
		return [
			$this->buildTitleControl(),
			$this->buildIdControl(),
			$this->buildCommentControl(),
		];
	}

	private function buildTitleControl(): ActivityControlDto
	{
		return new ActivityControlDto(
			[
				'Name' => Loc::getMessage('BIZPROC_ACTIVITY_CONTROLS_BUILDER_TITLE_MSGVER_1') ?? '',
				'Type' => \Bitrix\Bizproc\FieldType::STRING,
				'Required' => true,
				'FieldName' => 'title',
			],
			$this->getCurrentValue('Title'),
		);
	}

	private function buildIdControl(): ActivityControlDto
	{
		return new ActivityControlDto(
			[
				'Name' => Loc::getMessage('BIZPROC_ACTIVITY_CONTROLS_BUILDER_ID') ?? '',
				'Type' => \Bitrix\Bizproc\FieldType::STRING,
				'Required' => true,
				'Hidden' => true,
				'FieldName' => 'activity_id',
			],
			$this->activity['Name'] ?? null,
		);
	}

	private function buildCommentControl(): ActivityControlDto
	{
		return new ActivityControlDto(
			[
				'Name' => Loc::getMessage('BIZPROC_ACTIVITY_CONTROLS_BUILDER_COMMENT_MSGVER_1') ?? '',
				'Type' => \Bitrix\Bizproc\FieldType::STRING,
				'Required' => false,
				'Hidden' => true,
				'FieldName' => 'activity_editor_comment',
			],
			$this->getCurrentValue('EditorComment'),
		);
	}

	protected function buildPropertyControls(): array
	{
		$propertiesMap = $this->configurator->getPropertiesMap();

		$propertiesData = [];
		$projectValues = [];
		foreach ($propertiesMap as $key => $property)
		{
			// Skip service properties that belong to the complex-activity framework
			// (e.g. FieldType::RULES used by extractRulePropertyValue) — they must be
			// present in the properties map for the complex controller but must not
			// be rendered as UI controls in the base-settings block.
			if (($property['Type'] ?? '') === \Bitrix\Bizproc\FieldType::RULES)
			{
				continue;
			}

			$property['FieldName'] ??= $key;
			if (array_key_exists('RequiredWhen', $property))
			{
				$property['Required'] = $this->getRequiredSettingsService()->isRequired(
					$property,
					$this->activity['Properties'] ?? [],
				);
			}
			$value = $this->getCurrentValue($key, $property);
			$templateBlockInput = TemplateBlockFieldAdapter::buildCapability(
				$this->configurator->getActivityType(),
				$key,
				$property,
			);

			// Getter/Setter are server-side Closures used to read/write legacy properties;
			// they must not leak into the serialized control JSON (a Closure encodes as {}).
			unset($property['Getter'], $property['Setter']);

			if (self::isProjectControl($property) && $this->isTrustedProjectPropertyValue($key, $value))
			{
				$projectValues[] = $value;
			}

			$propertiesData[] = [$key, $property, $value, $templateBlockInput];
		}

		$this->projectContext->getProjectFieldStateResolver()->preload(
			$projectValues,
			$this->projectContext->userId,
			$this->projectContext->workflowConstants,
		);

		$printables = $this->buildUserPrintables($propertiesData);

		$properties = [];
		foreach ($propertiesData as $index => [$key, $property, $value, $templateBlockInput])
		{
			$property = self::normalizeClientProperty($property);
			if (isset($printables[$index]))
			{
				$property['Printable'] = $printables[$index];
			}

			$properties[] = new ActivityControlDto($property, $value, array_merge(
				$this->buildMeta($key, $property, $value),
				$this->buildEntitySelectorItemsMeta($property, $value),
				$this->buildVisibilityMeta($key, $property),
				$templateBlockInput === null ? [] : ['templateBlockInput' => $templateBlockInput],
			));
		}

		return $properties;
	}

	/**
	 * The printable string of every user control, as the legacy control shows it: the value, or the default when
	 * the value is empty. The users of all controls are loaded in one query. A control that fails to print gets
	 * no text; a failed load leaves without text only the controls that name users.
	 *
	 * @param array $propertiesData [key, property, value] of the controls.
	 * @return array<int, array{source: mixed, text: string|null}> By the index of the control.
	 */
	private function buildUserPrintables(array $propertiesData): array
	{
		if ($this->printDocumentType === null)
		{
			return [];
		}

		$sources = [];
		foreach ($propertiesData as $index => [, $property, $value])
		{
			if (($property['Type'] ?? null) !== FieldType::USER)
			{
				continue;
			}

			$source = self::isEmptyUserValue($value) ? ($property['Default'] ?? null) : $value;
			if (self::isEmptyUserValue($source))
			{
				continue;
			}

			$sources[$index] = is_array($source) ? array_values($source) : $source;
		}

		$texts = $this->createValuePrinter()->printValues($sources, $this->printDocumentType);

		$printables = [];
		foreach ($sources as $index => $source)
		{
			$printables[$index] = ['source' => $source, 'text' => $texts[$index] ?? null];
		}

		return $printables;
	}

	/**
	 * The required state of a setting with `RequiredWhen` by the saved values. Visibility is left to the client,
	 * which draws it, so a setting hidden by `Visibility` keeps the state of its `RequiredWhen`.
	 */
	private function getRequiredSettingsService(): RequiredSettingsService
	{
		$this->requiredSettingsService ??= new RequiredSettingsService(skipHiddenSettings: false);

		return $this->requiredSettingsService;
	}

	/**
	 * The service that prints the values of user controls.
	 */
	protected function createValuePrinter(): UserValuePrinter
	{
		return new UserValuePrinter();
	}

	private static function isEmptyUserValue(mixed $value): bool
	{
		return $value === null || $value === '' || $value === [];
	}

	private static function normalizeClientProperty(array $property): array
	{
		foreach (['Depends', 'Visibility', 'RequiredWhen'] as $declarationKey)
		{
			if (is_array($property[$declarationKey] ?? null))
			{
				$property[$declarationKey] = self::normalizeClientDeclaration($property[$declarationKey]);
			}
		}
		if (is_array($property['Visibility']['ValueKeys'] ?? null))
		{
			$property['Visibility']['ValueKeys'] = array_values($property['Visibility']['ValueKeys']);
		}

		return $property;
	}

	private static function normalizeClientDeclaration(array $declaration): array
	{
		if (is_array($declaration['Inputs'] ?? null))
		{
			foreach ($declaration['Inputs'] as $inputKey => $input)
			{
				if (is_array($input) && is_array($input['Allowed'] ?? null))
				{
					$declaration['Inputs'][$inputKey]['Allowed'] = array_values($input['Allowed']);
				}
			}
		}
		if (is_array($declaration['When'] ?? null))
		{
			$declaration['When'] = self::normalizeClientCondition($declaration['When']);
		}
		if (is_array($declaration['Cases'] ?? null))
		{
			foreach ($declaration['Cases'] as $caseKey => $case)
			{
				if (is_array($case) && is_array($case['When'] ?? null))
				{
					$declaration['Cases'][$caseKey]['When'] = self::normalizeClientCondition($case['When']);
				}
			}
		}

		return $declaration;
	}

	private static function normalizeClientCondition(array $when): array
	{
		if (($when['Op'] ?? null) === 'in' && is_array($when['Values'] ?? null))
		{
			$when['Values'] = array_values($when['Values']);
		}
		foreach (['all', 'any'] as $group)
		{
			if (!is_array($when[$group] ?? null))
			{
				continue;
			}

			$conditions = [];
			foreach ($when[$group] as $condition)
			{
				$conditions[] = is_array($condition) ? self::normalizeClientCondition($condition) : $condition;
			}
			$when[$group] = $conditions;
		}

		return $when;
	}

	private function buildEntitySelectorItemsMeta(array $property, mixed $value): array
	{
		if ($this->entitySelectorDocumentType === null || ($property['Type'] ?? null) !== FieldType::ENTITYSELECTOR)
		{
			return [];
		}

		if (self::staysOnServerRendering($property))
		{
			return [];
		}

		$selectedValue = is_array($value)
			? array_values(array_filter($value, static fn($item) => !\CBPActivity::isExpression($item)))
			: $value
		;
		if (\CBPActivity::isExpression($selectedValue))
		{
			return ['entitySelectorItems' => []];
		}

		try
		{
			$fieldType = new FieldType($property, $this->entitySelectorDocumentType, EntitySelector::class);
			$options = $fieldType->getOptions();
			$config =
				(new EntitySelectorConfigBuilder($fieldType, $selectedValue))
					->setSettings($fieldType->getSettings())
					->setOptions(is_array($options) ? $options : null)
					->build()
			;
		}
		catch (\Throwable)
		{
			return [];
		}

		return ['entitySelectorItems' => array_values($config['items'] ?? [])];
	}

	/**
	 * The one place deciding that an entityselector control stays with the server rendering: what the `select`
	 * type of bizproc.fields does not repeat, and a property that keeps the server selector by
	 * KEEP_SERVER_RENDERING_SETTING. The client converts only a control with meta.entitySelectorItems.
	 */
	private static function staysOnServerRendering(array $property): bool
	{
		$settings = is_array($property['Settings'] ?? null) ? $property['Settings'] : [];
		$dialogOptions = is_array($settings['dialogOptions'] ?? null) ? $settings['dialogOptions'] : [];

		if (
			($dialogOptions['footerOptions'] ?? null)
			|| ($settings['openLinkInSlider'] ?? null) === true
			|| ($settings['useObjectResponse'] ?? null) === true
			|| ($dialogOptions['hideOnSelect'] ?? null) === false
			|| ($settings[self::KEEP_SERVER_RENDERING_SETTING] ?? null) === true
			|| self::isProjectControl($property)
		)
		{
			return true;
		}

		$dialogEntities = is_array($dialogOptions['entities'] ?? null) ? $dialogOptions['entities'] : [];
		foreach ($dialogEntities as $entity)
		{
			if (($entity['id'] ?? null) === ProjectType::getType())
			{
				return true;
			}
		}

		return false;
	}

	private function buildVisibilityMeta(string $propertyKey, array $property): array
	{
		if (
			!array_key_exists('Visibility', $property)
			&& !array_key_exists('Depends', $property)
			&& !array_key_exists('RequiredWhen', $property)
		)
		{
			return [];
		}

		$declarations = SettingDeclarations::fromProperty($property);
		$properties = $this->activity['Properties'] ?? [];
		$values = [];
		foreach ([$declarations->visibility, $declarations->depends, $declarations->requiredWhen] as $declaration)
		{
			if ($declaration !== null)
			{
				$values += array_intersect_key($properties, $declaration->inputs);
			}
		}

		return [
			'settingKey' => $propertyKey,
			'visibilityValues' => $values,
		];
	}

	private function buildMeta(string $propertyKey, array $property, mixed $value): array
	{
		if (!self::isProjectControl($property))
		{
			return [];
		}

		if (!$this->isTrustedProjectPropertyValue($propertyKey, $value))
		{
			return [];
		}

		$projectState = $this->projectContext->getProjectFieldStateResolver()->resolve(
			$value,
			$this->projectContext->userId,
			$this->projectContext->workflowConstants,
		);
		if ($projectState === null)
		{
			return [];
		}

		return ['projectState' => $projectState];
	}

	private static function isProjectControl(array $property): bool
	{
		if (($property['Type'] ?? null) === ProjectType::getType())
		{
			return true;
		}

		if (($property['Type'] ?? null) !== FieldType::ENTITYSELECTOR)
		{
			return false;
		}

		$settings = $property['Settings'] ?? [];
		if (($settings['entity']['id'] ?? null) === ProjectType::getType())
		{
			return true;
		}

		foreach (($settings['entities'] ?? []) as $entity)
		{
			if (($entity['id'] ?? null) === ProjectType::getType())
			{
				return true;
			}
		}

		return false;
	}

	private function isTrustedProjectPropertyValue(string $propertyKey, mixed $value): bool
	{
		if ($this->projectContext->trustedPropertyValues === null)
		{
			return true;
		}

		if (!array_key_exists($propertyKey, $this->projectContext->trustedPropertyValues))
		{
			return false;
		}

		$trustedValueKey = $this->projectContext
			->getProjectFieldStateResolver()
			->getProjectValueTrustKey($this->projectContext->trustedPropertyValues[$propertyKey])
		;
		if ($trustedValueKey === null)
		{
			return false;
		}

		return $this->projectContext->getProjectFieldStateResolver()->getProjectValueTrustKey($value) === $trustedValueKey;
	}

	protected function getCurrentValue(string $propertyKey, array $property = [])
	{
		$value = $this->activity['Properties'][$propertyKey] ?? ($property['Default'] ?? null);

		$getter = $property['Getter'] ?? null;
		if (is_callable($getter) && $getter instanceof Closure)
		{
			$property['Id'] ??= $propertyKey;
			$dialog = new PropertiesDialog('', []);
			$value = $property['Getter']($dialog, $property, $this->activity, false);
		}

		return $value;
	}
}
