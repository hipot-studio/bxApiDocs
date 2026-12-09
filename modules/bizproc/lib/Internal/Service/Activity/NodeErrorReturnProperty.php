<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Activity;

use Bitrix\Bizproc\Activity\ActivityDescription;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Public\Feature\Node\NodeErrorHandlingFlag;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Localization\Loc;

/**
 * The ErrorMessage field of a node with the failure contract in the RETURN of its description, behind the
 * feature flag. Every description of a file activity leaves {@see \Bitrix\Bizproc\Runtime\ActivitySearcher\Searcher}
 * through it, so the editor, the catalog of the legacy designer, robots and the properties dialog of a REST
 * application read the same RETURN.
 *
 * The node is recognised by the NODE_FAILURE_REPORTER marker of its description, the activity class is never
 * included; a REST activity description is built from the database and has no marker.
 */
final class NodeErrorReturnProperty
{
	public const SETTING = 'NODE_ERROR_RETURN';

	private const FIELD = 'ErrorMessage';

	public static function apply(ActivityDescription $description): ActivityDescription
	{
		if (!$description->isNodeFailureReporter() || !Feature::isEnabled(NodeErrorHandlingFlag::class))
		{
			return $description;
		}

		$return = $description->getReturn();
		if (isset($return[self::FIELD]))
		{
			$return[self::FIELD]['SETTINGS'] = [
				...(array)($return[self::FIELD]['SETTINGS'] ?? []),
				self::SETTING => true,
			];

			return $description->setReturn($return);
		}

		Loc::loadMessages(__FILE__);
		$return[self::FIELD] = [
			'NAME' => Loc::getMessage('BIZPROC_NODE_ERROR_RETURN_PROPERTY_TITLE') ?? '',
			'TYPE' => FieldType::STRING,
			'SETTINGS' => [self::SETTING => true],
		];

		return $description->setReturn($return);
	}
}
