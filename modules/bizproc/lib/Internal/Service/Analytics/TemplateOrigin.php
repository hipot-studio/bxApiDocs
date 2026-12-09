<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Analytics;

use Bitrix\Bizproc\Api\Enum\Template\CreateSource;
use Bitrix\Bizproc\Api\Enum\Template\CreationMethod;
use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Workflow\Template\Converter\NodesToTemplate;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateSettingsTable;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;

/**
 * Where a template comes from, as the product analytics tells it: the editor it was created in and the way it was
 * created. Neither is a column of its own. The editor is the type of the template, and the way is told by the row
 * and its settings: the source of a copy a scenario made, the code of the system agent the user took, or else the
 * mark the server wrote when it created the row {@see WorkflowTemplateSettingsTable::CREATION_METHOD}.
 */
final class TemplateOrigin
{
	public const CREATED_NODES = 'nodes';
	public const CREATED_LEGACY = 'legacy';

	private const SETTING_RELATION_SUFFIX = '_SETTING';

	/**
	 * @param string|null $createdIn nodes or legacy, null for a template that is not there
	 * @param CreationMethod|null $method null when nothing tells it - a row made before the mark, for one
	 */
	public function __construct(
		public readonly ?string $createdIn,
		public readonly ?CreationMethod $method,
	)
	{
	}

	/**
	 * Returns the origin of a template being created in an editor: the editor itself, and from scratch.
	 *
	 * @param bool $isNewEditor
	 * @return self
	 */
	public static function ofNewTemplate(bool $isNewEditor): self
	{
		return new self($isNewEditor ? self::CREATED_NODES : self::CREATED_LEGACY, CreationMethod::Scratch);
	}

	/**
	 * Reads the origin of a stored template in one query: the row with the settings that tell its way of creation
	 * joined to it. A template that is not there has no origin at all.
	 *
	 * @param int $templateId
	 * @return self
	 */
	public static function read(int $templateId): self
	{
		if ($templateId <= 0)
		{
			return new self(null, null);
		}

		$settingNames = [
			WorkflowTemplateSettingsTable::ORIGIN_SYSTEM_CODE,
			WorkflowTemplateSettingsTable::CREATION_METHOD,
		];

		$query = WorkflowTemplateTable::query()
			->setSelect(['TYPE', 'CREATE_SOURCE'])
			->where('ID', $templateId)
			->setLimit(1)
		;
		foreach ($settingNames as $name)
		{
			$relation = $name . self::SETTING_RELATION_SUFFIX;
			$query
				->registerRuntimeField(
					$relation,
					new Reference(
						$relation,
						WorkflowTemplateSettingsTable::class,
						Join::on('this.ID', 'ref.TEMPLATE_ID')->where('ref.NAME', $name),
						['join_type' => Join::TYPE_LEFT],
					),
				)
				->addSelect($relation . '.VALUE', $name)
			;
		}

		$row = $query->fetch();
		if (!$row)
		{
			return new self(null, null);
		}

		return self::resolve($row['TYPE'], $row['CREATE_SOURCE'], array_intersect_key($row, array_flip($settingNames)));
	}

	/**
	 * Tells the origin of a template by its row: the type gives the editor, and the way of creation is told, in
	 * this order, by the source of a copy a scenario made, the code of the origin of a system agent and the mark
	 * of the server. A mark of any other value tells nothing.
	 *
	 * @param string|null $templateType TYPE of the row
	 * @param string|null $createSource CREATE_SOURCE of the row
	 * @param array $settings the settings of the template, by name
	 * @return self
	 */
	public static function resolve(?string $templateType, ?string $createSource, array $settings): self
	{
		$isNodes = $templateType === WorkflowTemplateType::Nodes->value;

		return new self(
			$isNodes ? self::CREATED_NODES : self::CREATED_LEGACY,
			self::resolveMethod($createSource, $settings),
		);
	}

	/**
	 * Returns the editor a running process was created in, told by the root of its tree without a query.
	 *
	 * @param \CBPActivity $root
	 * @return string nodes or legacy
	 */
	public static function createdInOfRoot(\CBPActivity $root): string
	{
		return $root->getType() === NodesToTemplate::ROOT_NODE_TYPE ? self::CREATED_NODES : self::CREATED_LEGACY;
	}

	private static function resolveMethod(?string $createSource, array $settings): ?CreationMethod
	{
		if ($createSource === CreateSource::Scenario->value)
		{
			return CreationMethod::Scenario;
		}

		if ((string)($settings[WorkflowTemplateSettingsTable::ORIGIN_SYSTEM_CODE] ?? '') !== '')
		{
			return CreationMethod::SystemAgent;
		}

		$mark = CreationMethod::tryFrom((string)($settings[WorkflowTemplateSettingsTable::CREATION_METHOD] ?? ''));

		return $mark?->isStored() ? $mark : null;
	}
}
