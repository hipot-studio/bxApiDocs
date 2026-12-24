<?php

declare(strict_types=1);

namespace Bitrix\MailMobile\Internal\Integration\Mail\Label;

use Bitrix\Mail\Controller\LabelRule as LabelRuleController;
use Bitrix\Mail\Internal\Service\Label\LabelColor;
use Bitrix\Mail\Internal\Service\Label\LabelRuleService;
use Bitrix\Mail\Internal\Service\Label\LabelService;
use Bitrix\Mail\Internal\Service\Label\RuleConditionRegistry;
use Bitrix\Mail\Internal\Service\MessageList\LabelsPresenter;
use Bitrix\Main\Loader;

final class LabelCapabilities
{
	public function __construct(
		private readonly string $colorClass = LabelColor::class,
		private readonly string $ruleServiceClass = LabelRuleService::class,
		private readonly string $ruleControllerClass = LabelRuleController::class,
		private readonly string $conditionRegistryClass = RuleConditionRegistry::class,
		private readonly string $labelServiceClass = LabelService::class,
		private readonly string $labelsPresenterClass = LabelsPresenter::class,
	)
	{
	}

	/**
	 * @return array{colors: bool, rules: bool, messageLabels: bool}
	 */
	public function get(bool $labelsAvailable): array
	{
		if (!$labelsAvailable || !Loader::includeModule('mail'))
		{
			return self::none();
		}

		return [
			'colors' => class_exists($this->colorClass),
			'rules' => class_exists($this->ruleServiceClass)
				&& class_exists($this->ruleControllerClass)
				&& class_exists($this->conditionRegistryClass),
			'messageLabels' => class_exists($this->labelsPresenterClass)
				&& method_exists($this->labelServiceClass, 'getLabelIdsByMessages'),
		];
	}

	/**
	 * @return array{colors: false, rules: false, messageLabels: false}
	 */
	private static function none(): array
	{
		return [
			'colors' => false,
			'rules' => false,
			'messageLabels' => false,
		];
	}
}
