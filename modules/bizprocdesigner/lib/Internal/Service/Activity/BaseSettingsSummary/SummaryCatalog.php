<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\Activity\BaseSettingsSummary;

use Bitrix\Bizproc\Internal\Service\Container;
use Bitrix\Main\Localization\Loc;

/**
 * The closed list of the nodes whose base settings row shows a summary, and the fields each of them shows, in the
 * order of output. A node outside the list keeps the verdict of the row; extending the summary to another node is
 * one more entry here.
 *
 * The fields are property names of the map of the node. A field the map of a given node does not carry is skipped
 * by the summary: the additional fields of `crmautomationtrigger` exist only in the map of their own trigger class.
 */
final class SummaryCatalog
{
	public const KIND_PLAIN = 'plain';
	public const KIND_REACTION_MODE = 'reactionMode';
	public const KIND_CALL_LINE = 'callLine';
	public const KIND_SCHEDULE = 'schedule';

	private const LABEL_MESSAGE_PREFIX = 'BIZPROCDESIGNER_BASE_SETTINGS_SUMMARY_LABEL_';

	private const CATEGORIES = [['categoryId', 'CATEGORIES', self::KIND_PLAIN]];

	/** Normalized activity code => list of [field, label code, kind]. */
	private const NODES = [
		'crmautomationtrigger' => [
			['Document', null, self::KIND_PLAIN],
			['form_id', 'FORM', self::KIND_PLAIN],
			['config_id', 'OPEN_LINE', self::KIND_PLAIN],
			['taskStatus', 'STATUS', self::KIND_PLAIN],
			['LINE_NUMBER', 'CALL_LINE', self::KIND_CALL_LINE],
		],
		'crmentityfieldchangedtrigger' => [
			['ReactionMode', null, self::KIND_REACTION_MODE],
			['Fields', 'FIELDS', self::KIND_PLAIN],
			['categoryId', 'CATEGORIES', self::KIND_PLAIN],
		],
		'fieldchangedtrigger' => [
			['Fields', 'FIELDS', self::KIND_PLAIN],
		],
		'crmentitycreatetrigger' => self::CATEGORIES,
		'crmdealmanualstarttrigger' => self::CATEGORIES,
		'crmsmartmanualstarttrigger' => self::CATEGORIES,
		'taskschangedtrigger' => [
			['ReactionMode', null, self::KIND_REACTION_MODE],
			['Fields', 'FIELDS', self::KIND_PLAIN],
		],
		'tasksstatuschangedtrigger' => [
			['Status', 'STATUSES', self::KIND_PLAIN],
		],
		'scheduledtrigger' => [
			['ScheduleType', null, self::KIND_SCHEDULE],
		],
	];

	/**
	 * @return list<array{field: string, labelCode: ?string, kind: string}>|null Null for a node outside the list.
	 */
	public function getFields(string $activityType): ?array
	{
		$code = Container::instance()->getActivitySearcherService()->normalizeActivityCode(trim($activityType));
		$fields = self::NODES[$code] ?? null;
		if ($fields === null)
		{
			return null;
		}

		return array_map(
			static fn(array $field): array => ['field' => $field[0], 'labelCode' => $field[1], 'kind' => $field[2]],
			$fields,
		);
	}

	/** Caption of an item of the summary; null when the language has none, the caller falls back to the map. */
	public function getLabel(string $labelCode, array $replace = []): ?string
	{
		$label = Loc::getMessage(self::LABEL_MESSAGE_PREFIX . $labelCode, $replace);

		return is_string($label) && $label !== '' ? $label : null;
	}
}
