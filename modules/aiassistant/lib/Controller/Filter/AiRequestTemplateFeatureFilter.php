<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller\Filter;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\RequestTemplate\Enum\ErrorCode;
use Bitrix\Main\Engine\ActionFilter\Base;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;

/**
 * The one place that decides whether the catalog of request templates exists for this portal.
 *
 * The refusal carries ACCESS_DENIED of the launch contract and not a transport code: the client
 * tells the cases apart by the code alone, and a feature that is off is, for it, the catalog being
 * closed rather than the action being missing.
 */
final class AiRequestTemplateFeatureFilter extends Base
{
	public const FEATURE_OPTION_NAME = 'ai_request_templates_available';

	private readonly ?Feature $feature;

	public function __construct(?Feature $feature = null)
	{
		parent::__construct();

		$this->feature = $feature;
	}

	public function onBeforeAction(Event $event): ?EventResult
	{
		if ($this->getFeature()->isBitrixGptV2Available(self::FEATURE_OPTION_NAME))
		{
			return null;
		}

		$this->addError(ErrorCode::AccessDenied->toError());

		return new EventResult(EventResult::ERROR, null, null, $this);
	}

	private function getFeature(): Feature
	{
		return $this->feature ?? Feature::getInstance();
	}
}
