<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Activity;

use Bitrix\Bizproc\Activity\Dto\NodeActionSettings;
use Bitrix\Bizproc\Activity\Dto\NodeSettings;
use Bitrix\Bizproc\Activity\Dto\Complex;

final class ActivityDescription implements \JsonSerializable
{
	public const DEFAULT_ACTIVITY_JS_CLASS = 'BizProcActivity';

	private string $name;
	private string $description;
	private string $aiDescription;
	private string $nodeDescription = '';
	private array $type;
	private ?string $class = null;
	private ?string $jsClass = null;
	private ?string $nodeType = null;
	private ?NodeSettings $nodeSettings = null;
	private array $category = [];
	private array $locked = [];
	private array $groups = [];
	private string $icon = '';
	private ?int $colorIndex = null;
	private ?int $contentBlockColor = null;
	private ?int $sort = null;
	private array $return = [];
	private array $additionalResult = [];
	private string $pathToActivity = '';

	private ?array $robotSettings = null;
	private ?array $filter = null;
	private ?NodeActionSettings $nodeActionSettings = null;
	private ?Complex\Settings $complexActivitySettings = null;
	private ?array $presets = null;
	private ?string $presetId = null;
	private bool $excluded = false;
	private bool $deprecated = false;
	private bool $nodeFailureReporter = false;
	private bool $aiAutoDescriptionAllowed = true;
	private array $rawData = [];

	public function __construct(
		?string $name,
		?string $description,
		array $type,
	) {
		$this->name = (string)$name;
		$this->description = (string)$description;
		$this->type = $type;

		\Bitrix\Main\Loader::includeModule('ui');
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function getDescription(): string
	{
		return $this->description;
	}

	public function setNodeDescription(string $nodeDescription): self
	{
		$this->nodeDescription = $nodeDescription;

		return $this;
	}

	public function getNodeDescription(): string
	{
		return $this->nodeDescription !== '' ? $this->nodeDescription : $this->getDescription();
	}

	public function getType(): array
	{
		return $this->type;
	}

	public function setClass(string $class): self
	{
		$this->class = $class;

		return $this;
	}

	public function getClass(): ?string
	{
		return $this->class;
	}

	public function setJsClass(string $class): self
	{
		$this->jsClass = $class;

		return $this;
	}

	public function getJsClass(): ?string
	{
		return $this->jsClass;
	}

	public function setNodeType(string $type): self
	{
		$this->nodeType = $type;

		return $this;
	}

	public function getNodeType(): ?string
	{
		return $this->nodeType;
	}

	public function setNodeSettings(NodeSettings|array $settings): self
	{
		$this->nodeSettings = is_array($settings) ? NodeSettings::fromArray($settings) : $settings;

		return $this;
	}

	public function getNodeSettings(): ?NodeSettings
	{
		return $this->nodeSettings;
	}

	public function setCategory(array $category): self
	{
		$this->category = $category;

		return $this;
	}

	public function getCategory(): array
	{
		return $this->category;
	}

	public function setLocked(array $locked): self
	{
		$this->locked = $locked;

		return $this;
	}

	public function getLocked(): array
	{
		return $this->locked;
	}

	public function getGroups(): array
	{
		return $this->groups;
	}

	public function setGroups(array $groups): self
	{
		$this->groups = $groups;

		return $this;
	}

	public function getIcon(): string
	{
		return $this->icon;
	}

	public function setIcon(string $icon): self
	{
		$this->icon = $icon;

		return $this;
	}

	public function getColorIndex(): ?int
	{
		return $this->colorIndex;
	}

	public function setColorIndex(int $index): self
	{
		$this->colorIndex = $index;

		return $this;
	}

	public function getContentBlockColor(): ?int
	{
		return $this->contentBlockColor;
	}

	public function setContentBlockColor(int $index): self
	{
		$this->contentBlockColor = $index;

		return $this;
	}

	public function getSort(): ?int
	{
		return $this->sort;
	}

	public function setSort(int $sort): self
	{
		$this->sort = $sort;

		return $this;
	}

	public function setReturn(array $return): self
	{
		$this->return = $return;

		return $this;
	}

	public function getReturn(): array
	{
		return $this->return;
	}

	public function setAdditionalResult(array $additionalResult): self
	{
		$this->additionalResult = $additionalResult;

		return $this;
	}

	public function getAdditionalResult(): array
	{
		return $this->additionalResult;
	}

	public function setPathToActivity(string $path): self
	{
		$this->pathToActivity = $path;

		return $this;
	}

	public function getPathToActivity(): string
	{
		return $this->pathToActivity;
	}

	public function setRobotSettings(array $settings): self
	{
		$this->robotSettings = $settings;

		return $this;
	}

	public function getRobotSettings(): ?array
	{
		return $this->robotSettings;
	}

	public function setFilter(array $filter): self
	{
		$this->filter = $filter;

		return $this;
	}

	public function getFilter(): ?array
	{
		return $this->filter;
	}

	public function setPresets(array $presets): self
	{
		$this->presets = $presets;

		return $this;
	}

	public function getPresets(): ?array
	{
		return $this->presets;
	}

	public function setPresetId(string $presetId): self
	{
		$this->presetId = $presetId;

		return $this;
	}

	public function getPresetId(): ?string
	{
		return $this->presetId;
	}

	public function setComplexActivitySettings(Complex\Settings|array|null $settings): self
	{
		if (is_array($settings))
		{
			$settings = Complex\Settings::fromArray($settings);
		}

		$this->complexActivitySettings = $settings;

		return $this;
	}

	public function getComplexActivitySettings(): ?Complex\Settings
	{
		return $this->complexActivitySettings;
	}

	/**
	 * Whether the node is served by the unified settings panel: owning a complex-settings descriptor, its
	 * own or one completed by
	 * {@see \Bitrix\Bizproc\Internal\Service\Activity\UnifiedPanelDescriptorProvider}, is the marker.
	 * Derived and never stored, so a saved block and the catalog item of the same activity cannot disagree.
	 */
	public function isServedByUnifiedPanel(): bool
	{
		return $this->complexActivitySettings !== null;
	}

	public function setNodeActionSettings(NodeActionSettings|array $settings): self
	{
		$this->nodeActionSettings = is_array($settings) ? NodeActionSettings::fromArray($settings) : $settings;

		return $this;
	}

	/** Legacy array projection: the public contract shipped with `?array`, external code may index it. */
	public function getNodeActionSettings(): ?array
	{
		return $this->nodeActionSettings?->toArray();
	}

	public function getNodeActionSettingsDto(): ?NodeActionSettings
	{
		return $this->nodeActionSettings;
	}

	/**
	 * @param string $aiDescription
	 *
	 * @return ActivityDescription
	 */
	public function setAiDescription(string $aiDescription): self
	{
		$this->aiDescription = $aiDescription;

		return $this;
	}

	private function getAiDescription(): string
	{
		return $this->aiDescription ?? '';
	}

	/**
	 * Suitability marker: when disabled, the AI settings schema of the activity must not be derived
	 * automatically from its properties map. A manual `.ai.php` description still works.
	 */
	public function setAiAutoDescription(string|bool $value): self
	{
		$this->aiAutoDescriptionAllowed = is_bool($value) ? $value : ($value !== 'N');

		return $this;
	}

	public function isAiAutoDescriptionAllowed(): bool
	{
		return $this->aiAutoDescriptionAllowed;
	}

	public function applyPreset(array $preset): self
	{
		$data = $this->toArray();

		if (!empty($preset['NAME']))
		{
			$data['NAME'] = $preset['NAME'];
		}

		if (!empty($preset['DESCRIPTION']))
		{
			$data['DESCRIPTION'] = $preset['DESCRIPTION'];
			unset($data['NODE_DESCRIPTION']);
		}

		if (!empty($preset['PROPERTIES']))
		{
			$data['PROPERTIES'] = $preset['PROPERTIES'];
		}

		if (!empty($preset['NODE_ICON']))
		{
			$data['NODE_ICON'] = $preset['NODE_ICON'];
		}

		if (!empty($preset['COLOR_INDEX']))
		{
			$data['COLOR_INDEX'] = $preset['COLOR_INDEX'];
		}

		if (!empty($preset['ID']))
		{
			$data['PRESET_ID'] = $preset['ID'];
		}

		if (!empty($preset['SORT']))
		{
			$data['SORT'] = $preset['SORT'];
		}

		if (!empty($preset['GROUPS']))
		{
			$data['GROUPS'] = $preset['GROUPS'];
		}

		return self::makeFromArray($data);
	}

	public function setExcluded(bool $excluded): self
	{
		$this->excluded = $excluded;

		return $this;
	}

	public function getExcluded(): bool
	{
		return $this->excluded;
	}

	public function setDeprecated(bool $deprecated): self
	{
		$this->deprecated = $deprecated;

		return $this;
	}

	public function getDeprecated(): bool
	{
		return $this->deprecated;
	}

	/**
	 * Marks a node implementing {@see \Bitrix\Bizproc\Public\Activity\Interface\NodeFailureReporter}, so its
	 * failure field can be built from the description without including the activity class.
	 */
	public function setNodeFailureReporter(bool $value = true): self
	{
		$this->nodeFailureReporter = $value;

		return $this;
	}

	public function isNodeFailureReporter(): bool
	{
		return $this->nodeFailureReporter;
	}

	public function set(string $key, mixed $value): self
	{
		// forbidden to change
		if (in_array($key, ['NAME', 'DESCRIPTION', 'TYPE'], true))
		{
			return $this;
		}

		switch ($key)
		{
			case 'CLASS':
				$this->setClass($value);
				break;
			case 'JSCLASS':
				$this->setJsClass($value);
				break;
			case 'NODE_TYPE':
				$this->setNodeType($value);
				break;
			case 'NODE_SETTINGS':
				$this->setNodeSettings($value);
				break;
			case 'CATEGORY':
				$this->setCategory($value);
				break;
			case 'GROUPS':
				$this->setGroups($value);
				break;
			case 'LOCKED':
				$this->setLocked($value);
				break;
			case 'NODE_ICON':
				$this->setIcon($value);
				break;
			case 'COLOR_INDEX':
				$this->setColorIndex($value);
				break;
			case 'CONTENT_BLOCK_COLOR':
				$this->setContentBlockColor($value);
				break;
			case 'SORT':
				$this->setSort($value);
				break;
			case 'RETURN':
				$this->setReturn($value);
				break;
			case 'PATH_TO_ACTIVITY':
				$this->setPathToActivity($value);
				break;
			case 'ROBOT_SETTINGS':
				$this->setRobotSettings($value);
				break;
			case 'EXCLUDED':
				$this->setExcluded($value);
				break;
			case 'DEPRECATED':
				$this->setDeprecated($value);
				break;
			case 'NODE_FAILURE_REPORTER':
				$this->setNodeFailureReporter((bool)$value);
				break;
			case 'FILTER':
				$this->setFilter($value);
				break;
			case 'NODE_ACTION_SETTINGS':
				$this->setNodeActionSettings($value);
				break;
			case 'COMPLEX_ACTIVITY_SETTINGS':
				$this->setComplexActivitySettings($value);
				break;
			case 'PRESETS':
				$this->setPresets($value);
				break;
			case 'PRESET_ID':
				$this->setPresetId((string)$value);
				break;
			case 'ADDITIONAL_RESULT':
				$this->setAdditionalResult($value);
				break;
			case 'AI_DESCRIPTION':
				$this->setAiDescription((string)$value);
				break;
			case 'AI_AUTO_DESCRIPTION':
				$this->setAiAutoDescription($value);
				break;
			case 'NODE_DESCRIPTION':
				$this->setNodeDescription((string)$value);
				break;
			default:
				$this->rawData[$key] = $value;
		}

		return $this;
	}

	public function get(string $key): mixed
	{
		return match ($key)
		{
			'NAME' => $this->getName(),
			'DESCRIPTION' => $this->getDescription(),
			'AI_DESCRIPTION' => $this->getAiDescription(),
			'NODE_DESCRIPTION' => $this->nodeDescription,
			'TYPE' => $this->getType(),
			'CLASS' => $this->getClass(),
			'JSCLASS' => $this->getJsClass(),
			'NODE_TYPE' => $this->getNodeType(),
			'NODE_SETTINGS' => $this->getNodeSettings(),
			'CATEGORY' => $this->getCategory(),
			'LOCKED' => $this->getLocked(),
			'GROUPS' => $this->getGroups(),
			'NODE_ICON' => $this->getIcon(),
			'COLOR_INDEX' => $this->getColorIndex(),
			'CONTENT_BLOCK_COLOR' => $this->getContentBlockColor(),
			'SORT' => $this->getSort(),
			'RETURN' => $this->getReturn(),
			'PATH_TO_ACTIVITY' => $this->getPathToActivity(),
			'ROBOT_SETTINGS' => $this->getRobotSettings(),
			'EXCLUDED' => $this->getExcluded(),
			'DEPRECATED' => $this->getDeprecated(),
			'NODE_FAILURE_REPORTER' => $this->isNodeFailureReporter(),
			'FILTER' => $this->getFilter(),
			'NODE_ACTION_SETTINGS' => $this->getNodeActionSettings(),
			'COMPLEX_ACTIVITY_SETTINGS' => $this->getComplexActivitySettings(),
			'PRESETS' => $this->getPresets(),
			'PRESET_ID' => $this->getPresetId(),
			'ADDITIONAL_RESULT' => $this->getAdditionalResult(),
			'AI_AUTO_DESCRIPTION' => $this->isAiAutoDescriptionAllowed() ? 'Y' : 'N',
			default => $this->rawData[$key] ?? null,
		};
	}

	public static function makeFromArray(array $activity): self
	{
		$instance = new self(
			name: $activity['NAME'] ?? '',
			description: $activity['DESCRIPTION'] ?? '',
			type: is_array($activity['TYPE']) ? $activity['TYPE'] : [$activity['TYPE']],
		);

		if (isset($activity['FILTER']) && is_array($activity['FILTER']))
		{
			$instance->setFilter($activity['FILTER']);
		}

		if (isset($activity['COLOR_INDEX']) && is_int($activity['COLOR_INDEX']))
		{
			$instance->setColorIndex($activity['COLOR_INDEX']);
		}

		if (isset($activity['CONTENT_BLOCK_COLOR']) && is_int($activity['CONTENT_BLOCK_COLOR']))
		{
			$instance->setContentBlockColor($activity['CONTENT_BLOCK_COLOR']);
		}

		unset(
			$activity['NAME'],
			$activity['DESCRIPTION'],
			$activity['TYPE'],
			$activity['FILTER'],
			$activity['COLOR_INDEX'],
			$activity['CONTENT_BLOCK_COLOR'],
		);

		foreach ($activity as $key => $value)
		{
			if ($key === 'SIDE_EFFECT' || !empty($value))
			{
				$instance->set($key, $value);
			}
		}

		return $instance;
	}

	public function toArray(): array
	{
		$description = [
			'NAME' => $this->getName(),
			'DESCRIPTION' => $this->getDescription(),
			'TYPE' => $this->getType(),

			// specific
			'PATH_TO_ACTIVITY' => $this->getPathToActivity(),
		];

		if ($this->getClass())
		{
			$description['CLASS'] = $this->getClass();
		}

		if ($this->getJsClass())
		{
			$description['JSCLASS'] = $this->getJsClass();
		}

		if ($this->getNodeType())
		{
			$description['NODE_TYPE'] = $this->getNodeType();
		}

		if ($this->getNodeSettings())
		{
			$description['NODE_SETTINGS'] = $this->getNodeSettings()->toArray();
		}

		if ($this->getCategory())
		{
			$description['CATEGORY'] = $this->getCategory();
		}

		if ($this->getLocked())
		{
			$description['LOCKED'] = $this->getLocked();
		}

		if ($this->getGroups())
		{
			$description['GROUPS'] = $this->getGroups();
		}

		if ($this->getIcon())
		{
			$description['NODE_ICON'] = $this->getIcon();
		}

		if ($this->getColorIndex() !== null)
		{
			$description['COLOR_INDEX'] = $this->getColorIndex();
		}

		if ($this->getContentBlockColor() !== null)
		{
			$description['CONTENT_BLOCK_COLOR'] = $this->getContentBlockColor();
		}

		if ($this->getPresetId() !== null)
		{
			$description['PRESET_ID'] = $this->getPresetId();
		}

		if ($this->getSort() !== null)
		{
			$description['SORT'] = $this->getSort();
		}

		if ($this->getReturn())
		{
			$description['RETURN'] = $this->getReturn();
		}

		if ($this->getRobotSettings())
		{
			$description['ROBOT_SETTINGS'] = $this->getRobotSettings();
		}

		if ($this->getFilter())
		{
			$description['FILTER'] = $this->getFilter();
		}

		if ($this->getExcluded() === true)
		{
			$description['EXCLUDED'] = $this->getExcluded();
		}

		if ($this->getDeprecated() === true)
		{
			$description['DEPRECATED'] = $this->getDeprecated();
		}

		if ($this->isNodeFailureReporter())
		{
			$description['NODE_FAILURE_REPORTER'] = true;
		}

		if ($this->getPresets())
		{
			$description['PRESETS'] = $this->getPresets();
		}

		if ($this->nodeActionSettings !== null)
		{
			$description['NODE_ACTION_SETTINGS'] = $this->nodeActionSettings->toArray();
		}

		if ($this->getComplexActivitySettings())
		{
			$description['COMPLEX_ACTIVITY_SETTINGS'] = $this->getComplexActivitySettings()->toArray();
		}

		if ($this->getAdditionalResult())
		{
			$description['ADDITIONAL_RESULT'] = $this->getAdditionalResult();
		}

		if ($this->rawData)
		{
			$description = array_merge($this->rawData, $description);
		}

		if ($this->getAiDescription())
		{
			$description['AI_DESCRIPTION'] = $this->getAiDescription();
		}

		if ($this->nodeDescription !== '')
		{
			$description['NODE_DESCRIPTION'] = $this->nodeDescription;
		}

		if (!$this->isAiAutoDescriptionAllowed())
		{
			$description['AI_AUTO_DESCRIPTION'] = 'N';
		}

		return $description;
	}

	public function jsonSerialize(): array
	{
		return $this->toArray();
	}

	public function applyPresetById(string $presetId): self
	{
		$preset = $this->getPresetById($presetId);
		if ($preset === null)
		{
			return $this;
		}

		return $this->applyPreset($preset);
	}

	public function getPresetById(string $presetId): ?array
	{
		if ($this->presets === null || $presetId === '')
		{
			return null;
		}

		foreach ($this->presets as $preset)
		{
			$id = $preset['ID'] ?? null;
			if ($id === $presetId)
			{
				return $preset;
			}
		}

		return null;
	}
}
