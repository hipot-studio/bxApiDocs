<?php

namespace Bitrix\Bizproc\Workflow\Template;

use Bitrix\Bizproc\Public\ProcessData\Service\ProcessDataMechanicsResolver;
use Bitrix\Main\ORM;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;

/**
 * Class WorkflowTemplateSettingsTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_WorkflowTemplateSettings_Query query()
 * @method static EO_WorkflowTemplateSettings_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_WorkflowTemplateSettings_Result getById($id)
 * @method static EO_WorkflowTemplateSettings_Result getList(array $parameters = [])
 * @method static EO_WorkflowTemplateSettings_Entity getEntity()
 * @method static \Bitrix\Bizproc\Workflow\Template\EO_WorkflowTemplateSettings createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Workflow\Template\EO_WorkflowTemplateSettings_Collection createCollection()
 * @method static \Bitrix\Bizproc\Workflow\Template\EO_WorkflowTemplateSettings wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Workflow\Template\EO_WorkflowTemplateSettings_Collection wakeUpCollection($rows)
 */
class WorkflowTemplateSettingsTable extends DataManager
{
	// a launch marker changes state only while it is still in the state the caller expects
	use UpdateByFilterTrait;
	// a claim of a launch marker counts the rows it took, so a claim that had nothing to take is told apart
	use DeleteByFilterAndCountTrait;
	use DeleteByFilterTrait;

	const SHOW_CATEGORY_PREFIX = 'SHOW_CATEGORY_ID_';

	/**
	 * The code of the system agent a launched copy was made of. Written by the server alone, straight into the store,
	 * when it makes the copy.
	 * {@see \Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\AiAgentRepository::saveOriginSystemCode()}
	 */
	const ORIGIN_SYSTEM_CODE = 'ORIGIN_SYSTEM_CODE';
	const ORIGIN_SYSTEM_VERSION = 'ORIGIN_SYSTEM_VERSION';
	const ORIGIN_TEMPLATE_ID = 'ORIGIN_TEMPLATE_ID';

	/**
	 * Names under this prefix are written by the server itself, straight into the store, and never through the
	 * fields of a template: they carry the binding of a knowledge base to the agent that owns it.
	 * {@see \Bitrix\Bizproc\Internal\Integration\Rag\Repository\KnowledgeBaseTemplateBindingRepository}
	 */
	const RESERVED_NAME_PREFIX = 'RAG_KB_';
	public const TEMPLATE_BLOCK_ID_RESERVES_PREFIX = 'TEMPLATE_BLOCK_ID_RESERVES_';

	public const AI_AGENT_ANALYTICS_ACTIVATION_PENDING = 'AI_AGENT_ANALYTICS_ACTIVATION_PENDING';

	/**
	 * Marks a copy of an AI agent whose launch is not confirmed yet, the value is the unix time of the mark.
	 * Written by the server alone, straight into the store.
	 * {@see \Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\AiAgentRepository::markLaunchPending()}
	 */
	const AI_AGENT_LAUNCH_PENDING = 'AI_AGENT_LAUNCH_PENDING';

	/**
	 * The greatest user id of the portal at the moment a copy awaiting the confirmation of its launch was made:
	 * a chatbot registered above it was registered by the launch. Written by the server alone, straight into
	 * the store.
	 * {@see \Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\AiAgentRepository::markLaunchBotFloor()}
	 */
	const AI_AGENT_LAUNCH_BOT_FLOOR = 'AI_AGENT_LAUNCH_BOT_FLOOR';

	/**
	 * The way a process template came into being, a stored value of
	 * {@see \Bitrix\Bizproc\Api\Enum\Template\CreationMethod}. Written by the server alone, straight into the store,
	 * once and right after the row of the template.
	 * {@see \CBPWorkflowTemplateLoader::add()}
	 */
	public const CREATION_METHOD = 'CREATION_METHOD';

	/** Exact names the server reserves in addition to {@see self::RESERVED_NAME_PREFIX}. */
	const RESERVED_NAMES = [
		self::AI_AGENT_ANALYTICS_ACTIVATION_PENDING,
		self::AI_AGENT_LAUNCH_PENDING,
		self::AI_AGENT_LAUNCH_BOT_FLOOR,
		self::CREATION_METHOD,
		self::ORIGIN_SYSTEM_CODE,
		self::ORIGIN_TEMPLATE_ID,
	];

	const NAME_MAX_LENGTH = 255;

	public static function getTableName(): string
	{
		return 'b_bp_workflow_template_settings';
	}

	public static function getMap(): array
	{
		return [
			(new ORM\Fields\IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new ORM\Fields\IntegerField('TEMPLATE_ID'))
				->configureRequired()
			,
			(new ORM\Fields\StringField('NAME'))
				->configureRequired()
				->addValidator(new LengthValidator(null, self::NAME_MAX_LENGTH))
			,
			(new ORM\Fields\StringField('VALUE')),
			new ORM\Fields\Relations\Reference(
				'TEMPLATE',
				Entity\WorkflowTemplateTable::class,
				ORM\Query\Join::on('this.TEMPLATE_ID', 'ref.ID')
			),
		];
	}

	/**
	 * Whether the name belongs to the server: it starts with the reserved prefix or is one of the reserved names.
	 * Case is ignored the same way for both, the store compares NAME case-insensitively.
	 */
	public static function isReservedName(string $name): bool
	{
		$blockPrefix = self::TEMPLATE_BLOCK_ID_RESERVES_PREFIX;
		if (strncasecmp($name, $blockPrefix, strlen($blockPrefix)) === 0)
		{
			return true;
		}

		$prefix = self::RESERVED_NAME_PREFIX;
		if (strncasecmp($name, $prefix, strlen($prefix)) === 0)
		{
			return true;
		}

		foreach (self::RESERVED_NAMES as $reservedName)
		{
			if (strcasecmp($name, $reservedName) === 0)
			{
				return true;
			}
		}

		return false;
	}

	public static function deleteSettingsByFilter(array $filter): void
	{
		$result = static::getList([
			'filter' => $filter,
			'select' => ['ID']
		]);
		while ($row = $result->fetch())
		{
			static::delete($row['ID']);
		}

		ProcessDataMechanicsResolver::clearMarkerCache();
	}

	public static function addMultiSettings(array $rows): void
	{
		if (!empty($rows))
		{
			static::addMulti($rows, true);
		}
	}
}
