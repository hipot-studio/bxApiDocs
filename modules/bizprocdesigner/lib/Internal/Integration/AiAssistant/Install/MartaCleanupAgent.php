<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Install;

use Bitrix\AiAssistant\Trigger\Service\TriggerManagerService;
use Bitrix\BizprocDesigner\Internal\Service\Container;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\FeatureFlagRuleTable;
use Bitrix\Main\Config\Feature\FeatureFlagTable;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Closure;
use Throwable;

/**
 * One-off CAgent removing what the built-in assistant (Marta) left on a portal: the first-open trigger
 * registered in aiassistant and the stored value and rules of the assistant feature flag.
 *
 * The trigger action and the flag classes are removed from the module, so both are addressed by plain
 * strings, never by ::class. The flag rows are deleted through the ORM tables directly: the Feature API
 * needs the flag class, which no longer exists.
 *
 * Both steps are independent: a failure of one is logged and does not stop the other. The agent is
 * never rescheduled, an absent trigger or flag is the normal outcome.
 */
final class MartaCleanupAgent
{
	public const TRIGGER_ACTION_CLASS =
		'Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Trigger\Action\FirstTimeWorkflowEditorOpenAction';
	public const FLAG_CODE = 'Bitrix\BizprocDesigner\Public\Feature\Ai\AiAssistantFlag';

	private readonly Closure $deleteTrigger;
	private readonly Closure $deleteFlag;

	public static function execute(): string
	{
		return (new self())->run();
	}

	/**
	 * @param Closure(string): void|null $deleteTrigger receives the trigger action class
	 * @param Closure(string): void|null $deleteFlag receives the flag code
	 */
	public function __construct(?Closure $deleteTrigger = null, ?Closure $deleteFlag = null)
	{
		$this->deleteTrigger = $deleteTrigger ?? self::deleteTriggerByDefault(...);
		$this->deleteFlag = $deleteFlag ?? self::deleteFlagByDefault(...);
	}

	public function run(): string
	{
		try
		{
			($this->deleteTrigger)(self::TRIGGER_ACTION_CLASS);
		}
		catch (Throwable $e)
		{
			Container::getDefaultLogger()->error(
				'Marta cleanup agent failed to delete the assistant trigger: ' . $e->getMessage(),
			);
		}

		try
		{
			($this->deleteFlag)(self::FLAG_CODE);
		}
		catch (Throwable $e)
		{
			Container::getDefaultLogger()->error(
				'Marta cleanup agent failed to delete the assistant feature flag: ' . $e->getMessage(),
			);
		}

		return '';
	}

	private static function deleteTriggerByDefault(string $actionClass): void
	{
		if (!Loader::includeModule('aiassistant') || !class_exists(TriggerManagerService::class))
		{
			return;
		}

		// false means there is no such trigger, which is the expected state on most portals
		ServiceLocator::getInstance()->get(TriggerManagerService::class)->delete($actionClass);
	}

	private static function deleteFlagByDefault(string $flagCode): void
	{
		FeatureFlagTable::deleteByFilter(['=CODE' => $flagCode]);
		FeatureFlagRuleTable::deleteByFilter(['=FEATURE_CODE' => $flagCode]);
		Feature::clearCache();
	}
}
