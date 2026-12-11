<?php
namespace Bitrix\Crm\Entity;

use Bitrix\Crm;
use Bitrix\Crm\Integration\UI\EntityEditor\Configuration;
use Bitrix\Crm\Integration\UI\EntityEditor\DefaultEntityConfigFactory;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\UserPermissions\ConfigurationCallSite;
use Bitrix\Crm\Service\UserPermissions\ConfigurationScope;
use Bitrix\Crm\V2\Internal\Service\SystemField\EditorLayoutConcealment;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main;
use Bitrix\Ui\EntityForm\Scope;

class EntityEditorConfig
{
	public const CATEGORY_NAME = 'crm.entity.editor';

	protected $entityTypeID = \CCrmOwnerType::Undefined;
	protected $userID = 0;
	protected $scope = EntityEditorConfigScope::UNDEFINED;
	protected $userScopeId;
	protected $configuration;
	protected $extras = null;
	private ?EditorLayoutConcealment $layoutConcealment = null;

	public function __construct($entityTypeID, $userID, $scope, array $extras)
	{
		if (!Main\Loader::includeModule('ui'))
		{
			throw new Main\NotSupportedException('ui module is required');
		}

		$this->entityTypeID = (int)$entityTypeID;
		$this->setUserID($userID > 0 ? $userID : \CCrmSecurityHelper::GetCurrentUserID());
		$this->setScope($scope);
		$this->extras = $extras;
		$this->configuration = new \Bitrix\UI\Form\EntityEditorConfiguration(self::CATEGORY_NAME, $this->userID);
	}

	public static function createWithCurrentScope(int $entityTypeId, array $extras = [])
	{
		$userId = $extras['USER_ID'] ?? \CCrmSecurityHelper::GetCurrentUserID();
		$result = new self($entityTypeId, $userId, EntityEditorConfigScope::PERSONAL, $extras);
		$result->setCurrentScope();

		return $result;
	}

	public function getUserID()
	{
		return $this->userID;
	}

	public function setUserID($userID)
	{
		if(!is_int($userID))
		{
			$userID = (int)$userID;
		}
		$this->userID = max($userID, 0);
	}

	public function getScope()
	{
		return $this->scope;
	}

	private function setCurrentScope()
	{
		$configId = $this->getConfigId();
		$configScope = $this->configuration->getScope(
			Scope::getScopeNameOnUpdate('crm', $configId), true
		);
		if (!$configScope)
		{
			$configScope = $this->configuration->getScope($configId);
		}

		$userScopeId = 0;
		if (is_array($configScope))
		{
			$userScopeId = (int)$configScope['userScopeId'];
			$configScope = $configScope['scope'];
		}
		if (!Crm\Entity\EntityEditorConfigScope::isDefined($configScope))
		{
			$configScope = Crm\Entity\EntityEditorConfigScope::COMMON;
		}
		if (
			$configScope !== Crm\Entity\EntityEditorConfigScope::CUSTOM
			|| !$userScopeId
			|| !isset(Scope::getInstance($this->userID)->getUserScopes($configId, 'crm')[$userScopeId])
		)
		{
			$userScopeId = null;
			if ($configScope === Crm\Entity\EntityEditorConfigScope::CUSTOM)
			{
				$configScope = Crm\Entity\EntityEditorConfigScope::COMMON;
			}
		}

		$configScope = $this->rewriteConfigScopeByUserPermission($configScope);

		$this->setScope($configScope);
		if ($userScopeId > 0)
		{
			$this->setUserScopeId($userScopeId);
		}
	}

	public function setScope($scope)
	{
		if(!is_string($scope))
		{
			$scope = (string)$scope;
		}

		if(!Crm\Entity\EntityEditorConfigScope::isDefined($scope))
		{
			throw new Main\ArgumentException("Must belong to range specified by Crm\Entity\EntityEditorConfigScope");
		}
		$this->scope = $scope;
	}

	public function getUserScopeId()
	{
		return $this->userScopeId;
	}

	public function setUserScopeId(int $userScopeId)
	{
		$this->userScopeId = $userScopeId;
	}

	public static function isEntityTypeSupported($entityTypeID)
	{
		return $entityTypeID === \CCrmOwnerType::Lead
			|| $entityTypeID === \CCrmOwnerType::Deal
			|| $entityTypeID === \CCrmOwnerType::Contact
			|| $entityTypeID === \CCrmOwnerType::Company
			|| \CCrmOwnerType::isUseFactoryBasedApproach($entityTypeID);
	}

	public function getConfigId(): string
	{
		$optionName = $this->resolveOptionName();
		if($optionName === '')
		{
			$entityTypeName = \CCrmOwnerType::ResolveName($this->entityTypeID);
			throw new Main\NotSupportedException("The entity type '{$entityTypeName}' is not supported in current context.");
		}

		return $optionName;
	}

	protected function resolveOptionName(): string
	{
		return (new EntityEditorOptionBuilder($this->entityTypeID))
			->setCategoryId($this->categoryId())
			->setCustomerType($this->customerType())
			->build();
	}

	public function canDoOperation($operation)
	{
		if(strcasecmp($operation, EntityEditorConfigOperation::GET) === 0)
		{
			if($this->scope === Crm\Entity\EntityEditorConfigScope::PERSONAL)
			{
				return Container::getInstance()->getUserPermissions()->entityEditor()->canEditPersonalViewForUser((int)$this->userID);
			}
			elseif($this->scope === Crm\Entity\EntityEditorConfigScope::COMMON)
			{
				return true;
			}
		}
		elseif(strcasecmp($operation, EntityEditorConfigOperation::SET) === 0 ||
			strcasecmp($operation, EntityEditorConfigOperation::RESET) === 0
		)
		{
			if($this->scope === Crm\Entity\EntityEditorConfigScope::PERSONAL)
			{
				return Container::getInstance()->getUserPermissions()->entityEditor()->canEditPersonalViewForUser((int)$this->userID);
			}
			elseif($this->scope === Crm\Entity\EntityEditorConfigScope::COMMON)
			{
				return $this->canManageCommonViews();
			}
		}
		elseif(strcasecmp($operation, EntityEditorConfigOperation::FORCE_COMMON_SCOPE_FOR_ALL) === 0)
		{
			return $this->canManageCommonViews();
		}

		return false;
	}

	/**
	 * The right over the common layout of the card this configuration is of - the write path
	 * {@see ConfigurationCallSite::EntityEditorConfig} stands for. The card comes from the configuration
	 * itself, so the contour the right is read in is never named by the caller of the operation.
	 */
	private function canManageCommonViews(): bool
	{
		return Container::getInstance()->getUserPermissions()->configuration()->canManageCommonViews(
			ConfigurationCallSite::EntityEditorConfig,
			ConfigurationScope::ofEntityType($this->entityTypeID, $this->categoryId()),
		);
	}

	public function get()
	{
		if(!Crm\Entity\EntityEditorConfigScope::isDefined($this->scope) ||
			($this->scope === Crm\Entity\EntityEditorConfigScope::PERSONAL && $this->userID <= 0)
		)
		{
			throw new Main\InvalidOperationException("This operation is not permitted at current settings.");
		}

		if(
			$this->getScope() === Crm\Entity\EntityEditorConfigScope::CUSTOM
			&& $this->getUserScopeId()
		)
		{
			$result = Scope::getInstance()->getScopeById($this->getUserScopeId());
		}
		else
		{
			$result = $this->configuration->get($this->getConfigId(), $this->getScope());
		}

		if (!is_array($result))
		{
			return $result;
		}

		return $this->normalize(
			$this->layoutConcealment()->restore($result, $this->entityTypeID, $this->resolveOptionName()),
		);
	}

	public function getDefault(): ?array
	{
		return DefaultEntityConfigFactory::create($this->entityTypeID)?->get();
	}

	/**
	 * The stored layout the way a reader may be handed it: without the elements of the system fields closed
	 * to that reader. {@see self::get()} is for the code of the server alone - it names every field.
	 */
	public function getForReader(int $readerId): ?array
	{
		$layout = $this->get();
		if (!is_array($layout))
		{
			return null;
		}

		return $this->layoutConcealment()->withoutNames($layout, $this->namesClosedTo($readerId));
	}

	public function getDefaultForReader(int $readerId): ?array
	{
		$layout = $this->getDefault();
		if ($layout === null)
		{
			return null;
		}

		return $this->layoutConcealment()->withoutNames($layout, $this->namesClosedTo($readerId));
	}

	/**
	 * A layout of this card - stored, default or the one of a custom view - the way a reader may be handed it.
	 */
	public function forReader(array $layout, int $readerId): array
	{
		$concealment = $this->layoutConcealment();

		return $concealment->withoutNames(
			$concealment->restore($layout, $this->entityTypeID, $this->resolveOptionName()),
			$this->namesClosedTo($readerId),
		);
	}

	/**
	 * The layout a writer puts in place of the stored one, completed with the elements closed to that writer:
	 * the writer was not handed them, so a layout written without them must not lose them. Without a stored
	 * layout they are taken from the default one, the layout the writer was handed instead.
	 *
	 * @param array|null $stored the layout being replaced, when it is not the one this configuration stores
	 */
	public function withClosedElementsKept(array $layout, int $writerId, ?array $stored = null): array
	{
		$names = $this->namesClosedTo($writerId);
		if ($names === [])
		{
			return $layout;
		}

		$concealment = $this->layoutConcealment();
		if ($stored !== null)
		{
			$stored = $concealment->restore($stored, $this->entityTypeID, $this->resolveOptionName());
		}
		else
		{
			$stored = $this->get();
			if (!is_array($stored))
			{
				$stored = $this->getDefault() ?? [];
			}
		}

		return $concealment->keepNames($layout, $stored, $names);
	}

	/**
	 * @return list<string>
	 */
	private function namesClosedTo(int $userId): array
	{
		if (!EntityType::isValid($this->entityTypeID))
		{
			return [];
		}

		return $this->layoutConcealment()->closedNames(
			EntityType::fromId($this->entityTypeID),
			EditorLayoutConcealment::pipelineOf((int)$this->entityTypeID, $this->categoryId()),
			$userId,
		);
	}

	private function layoutConcealment(): EditorLayoutConcealment
	{
		return $this->layoutConcealment ??= new EditorLayoutConcealment();
	}

	public function getConfiguration(bool $useDefaultIfNotExists = false): ?Configuration
	{
		$config = $this->get();
		if (!is_array($config) && $useDefaultIfNotExists)
		{
			$config = $this->getDefault();
		}

		if (!is_array($config))
		{
			return null;
		}

		return Configuration::fromArray($config)
			->setEntityEditorConfig($this);
	}

	public function set(array $data)
	{
		if(empty($data))
		{
			throw new Main\ArgumentException("Must be not empty array.", "data");
		}

		if(
			!Crm\Entity\EntityEditorConfigScope::isDefined($this->scope)
			|| ($this->scope === Crm\Entity\EntityEditorConfigScope::PERSONAL && $this->userID <= 0)
		)
		{
			throw new Main\InvalidOperationException("This operation is not permitted at current settings.");
		}

		if ( // compatibility mode
			is_array($data) &&
			isset($data[0]['type']) &&
			$data[0]['type'] === 'section'
		)
		{
			$data = [
				[
					'name' => 'default_column',
					'type' => 'column',
					'elements' => $data
				]
			];
		}

		$this->configuration->set(
			$this->getConfigId(),
			$data,
			[
				'scope' => $this->getScope(),
				'userScopeId' => $this->getUserScopeId() ?: null,
			]
		);

		return true;
	}

	public function reset()
	{
		if(!Crm\Entity\EntityEditorConfigScope::isDefined($this->scope) ||
			($this->scope === Crm\Entity\EntityEditorConfigScope::PERSONAL && $this->userID <= 0)
		)
		{
			throw new Main\InvalidOperationException("This operation is not permitted at current settings.");
		}

		$optionName = $this->resolveOptionName();
		if($optionName === '')
		{
			$entityTypeName = \CCrmOwnerType::ResolveName($this->entityTypeID);
			throw new Main\NotSupportedException("The entity type '{$entityTypeName}' is not supported in current context.");
		}

		if($this->scope === Crm\Entity\EntityEditorConfigScope::COMMON)
		{
			$optionName = "{$optionName}_common";
		}

		return \CUserOptions::DeleteOption(
			self::CATEGORY_NAME,
			$optionName,
			$this->scope === Crm\Entity\EntityEditorConfigScope::COMMON,
			$this->scope === Crm\Entity\EntityEditorConfigScope::PERSONAL ? $this->userID : false
		);
	}

	public function forceCommonScopeForAll()
	{
		$optionName = $this->resolveOptionName();
		if($optionName === '')
		{
			$entityTypeName = \CCrmOwnerType::ResolveName($this->entityTypeID);
			throw new Main\NotSupportedException("The entity type '{$entityTypeName}' is not supported in current context.");
		}

		\CUserOptions::DeleteOptionsByName(self::CATEGORY_NAME, $optionName);
		\CUserOptions::DeleteOptionsByName(self::CATEGORY_NAME, "{$optionName}_scope");
	}

	public function normalize(array $data, array $options = [])
	{
		if ( // compatibility mode
			isset($data[0]) &&
			isset($data[0]['type']) &&
			$data[0]['type'] === 'column'
		)
		{
			$data = (array)$data[0]['elements'];
		}

		if (isset($options['remove_if_empty_name']) && $options['remove_if_empty_name'])
		{
			for($i = 0, $sectionCount = count($data); $i < $sectionCount; $i++)
			{
				if((isset($data[$i]['elements']) && is_array($data[$i]['elements'])))
				{
					for ($j = 0, $elementCount = count($data[$i]['elements']); $j < $elementCount; $j++)
					{
						if (
							!isset($data[$i]['elements'][$j]['name']) ||
							trim($data[$i]['elements'][$j]['name']) === ''
						)
						{
							unset($data[$i]['elements'][$j]);
						}
					}
				}
			}
		}

		return $data;
	}

	public function sanitize(array $data)
	{
		if(empty($data))
		{
			return array();
		}

		if(array_values($data) != $data)
		{
			$data = array_values($data);
		}

		$effectiveData = array();
		for($i = 0, $sectionCount = count($data); $i < $sectionCount; $i++)
		{
			if(isset($data[$i]['type']) && $data[$i]['type'] !== 'section')
			{
				continue;
			}

			if(!(isset($data[$i]['name']) && trim($data[$i]['name']) !== ''))
			{
				continue;
			}

			$effectiveSection = array(
				'type' => 'section',
				'name' => $data[$i]['name'],
				'title' =>
					(isset($data[$i]['title']) && is_string($data[$i]['title']))
						? $data[$i]['title']
						: $data[$i]['name']
			);

			$effectiveElements = array();
			if(isset($data[$i]['elements']) && is_array($data[$i]['elements']))
			{
				for($j = 0, $elementCount = count($data[$i]['elements']); $j < $elementCount; $j++)
				{
					if(!(isset($data[$i]['elements'][$j]['name']) && trim($data[$i]['elements'][$j]['name']) !== ''))
					{
						continue;
					}

					$effectiveElement = array('name' => $data[$i]['elements'][$j]['name']);
					if(isset($data[$i]['elements'][$j]['optionFlags'])
						&& is_numeric($data[$i]['elements'][$j]['optionFlags'])
					)
					{
						$effectiveElement['optionFlags'] = $data[$i]['elements'][$j]['optionFlags'];
					}
					if(isset($data[$i]['elements'][$j]['options'])
						&& is_array($data[$i]['elements'][$j]['options'])
					)
					{
						$effectiveElement['options'] = $data[$i]['elements'][$j]['options'];
					}

					$effectiveElements[] = $effectiveElement;
				}
			}
			$effectiveSection['elements'] = $effectiveElements;
			$effectiveData[] = $effectiveSection;
		}
		return $effectiveData;
	}

	public function check(array &$data, array &$errors)
	{
		if(empty($data))
		{
			$errors[] = "There are no data";
			return false;
		}

		if(array_values($data) != $data)
		{
			$errors[] = "The data must be indexed array.";
			return false;
		}

		for($i = 0, $sectionCount = count($data); $i < $sectionCount; $i++)
		{
			if(!isset($data[$i]['type']) || trim($data[$i]['type']) === '')
			{
				$data[$i]['type'] = 'section';
			}

			if(!(isset($data[$i]['type']) && $data[$i]['type'] === 'section'))
			{
				$errors[] = "Section at index {$i} have type '{$data[$i]['type']}'. The expected type is 'section'.";
				return false;
			}

			if(!(isset($data[$i]['name']) && trim($data[$i]['name']) !== ''))
			{
				$errors[] = "Section at index {$i} does not have name.";
				return false;
			}

			if(!(isset($data[$i]['title']) && is_string($data[$i]['title'])))
			{
				$errors[] = "Section at index {$i} does not have title.";
				return false;
			}

			if(!(isset($data[$i]['elements']) && is_array($data[$i]['elements'])))
			{
				$data[$i]['elements'] = array();
			}

			for($j = 0, $elementCount = count($data[$i]['elements']); $j < $elementCount; $j++)
			{
				if(!(isset($data[$i]['elements'][$j]['name']) && trim($data[$i]['elements'][$j]['name']) !== ''))
				{
					$errors[] = "Element at index {$j} in section at index {$i} does not have name.";
					return false;
				}
			}
		}

		return true;
	}

	public function isFormFieldVisible(string $fieldName): bool
	{
		static $data = [];
		$cacheKey = serialize([
			$this->entityTypeID,
			(string)$this->userID,
			(string)$this->scope,
			(string)$this->userScopeId,
			$this->extras
		]);

		if (!array_key_exists($cacheKey, $data))
		{
			$data[$cacheKey] = [];
			// A card whose layout was never saved is rendered from the default configuration, so its
			// fields are on the screen even though nothing is stored for the current scope.
			$config = $this->get();
			if (!is_array($config))
			{
				$config = $this->getDefault();
			}

			if (is_array($config))
			{
				foreach ($config as $section)
				{
					foreach ($section['elements'] ?? [] as $element)
					{
						$data[$cacheKey][] = $element['name'];
					}
				}
			}
		}

		return in_array($fieldName, $data[$cacheKey], true);
	}

	public function getFormField(string $fieldName): ?array
	{
		$config = $this->get();

		if (is_array($config))
		{
			foreach ($config as $section)
			{
				if (($section['elements'] ?? null) === null)
				{
					continue;
				}

				foreach ($section['elements'] as $element)
				{
					if ($element['name'] === $fieldName)
					{
						return $element;
					}
				}
			}
		}

		return null;
	}

	private function rewriteConfigScopeByUserPermission(?string $configScope): ?string
	{
		$categoryId = $this->extras['CATEGORY_ID'] ?? $this->extras['DEAL_CATEGORY_ID'] ?? 0;

		$isPersonalViewAllowed = Container::getInstance()
			->getUserPermissions($this->userID)
			->entityEditor()
			->canSwitchToPersonalView($this->entityTypeID, $categoryId)
		;

		if ($configScope === EntityEditorConfigScope::PERSONAL && !$isPersonalViewAllowed)
		{
			$configScope = EntityEditorConfigScope::COMMON;
		}

		return $configScope;
	}

	private function categoryId(): ?int
	{
		return $this->extras['CATEGORY_ID'] ?? $this->extras['DEAL_CATEGORY_ID'] ?? null;
	}

	private function customerType(): int
	{
		return isset($this->extras['LEAD_CUSTOMER_TYPE']) ? (int)$this->extras['LEAD_CUSTOMER_TYPE'] : Crm\CustomerType::UNDEFINED;
	}
}
