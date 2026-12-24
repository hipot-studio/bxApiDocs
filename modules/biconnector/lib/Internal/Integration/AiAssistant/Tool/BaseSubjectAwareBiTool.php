<?php

namespace Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool;

use Bitrix\AiAssistant\Definition\Tool\Contract\SubjectAwareToolContract;
use Bitrix\AiAssistant\Exceptions\AccessDeniedException;
use Bitrix\AiAssistant\Exceptions\McpException;
use Bitrix\AiAssistant\Exceptions\ValidationException;
use Bitrix\AiAssistant\Request\Dto\RequestSubjectDto;
use Bitrix\BIConnector\Integration\Superset\SupersetInitializer;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Operation\ImpactAwareTool;
use Bitrix\BIConnector\Internal\Operation\Builder\Argument\BuilderArgumentContract;

/**
 * Base of the BI tools that read the per-request signed subject. Shares its
 * behaviour with {@see BaseBiTool} through {@see BiToolBehaviour} and differs
 * only in the contract it extends.
 *
 * Tools below stay written against a single set of arguments: the pinned values
 * are applied here, before any tool sees them.
 */
abstract class BaseSubjectAwareBiTool extends SubjectAwareToolContract implements ImpactAwareTool
{
	use BiToolBehaviour;

	protected static function isPrivateChatRead(?RequestSubjectDto $subject): bool
	{
		return $subject !== null && method_exists($subject, 'isPrivateChatRead') && $subject->isPrivateChatRead();
	}

	/**
	 * Enforces the per-user BI-tools rate limit and lets the pinned context win
	 * over the arguments the model sent, then delegates to the base runner.
	 *
	 * The rate limit is the same window on the same user as in
	 * {@see BaseBiTool::run()}: only the interception has to be repeated, because
	 * the two contracts declare `run()` with incompatible signatures, while the
	 * check itself lives in {@see BiToolBehaviour::enforceRateLimit()}.
	 *
	 * @inheritDoc
	 * @throws McpException When the per-user rate limit is exceeded or the pinned context is unreadable.
	 */
	public function run(int $userId, ?RequestSubjectDto $subject, array $args = []): array
	{
		try
		{
			$this->assertAiToolsEnabled();
			$this->callerUserId = $userId;
			$this->enforceRateLimit($userId);
			$args = (new PinnedArgumentResolver())->apply($this, $subject, $args);
			if (BuilderArgumentContract::methodForTool($this->getName()) !== null)
			{
				$result = BuilderToolArguments::prepare($this->getName(), $args);
				if (!$result->isSuccess())
				{
					throw $this->toMcpException($result);
				}
				$args = $result->getData()['business'] + $result->getData()['control'];
			}

			return parent::run($userId, $subject, $args);
		}
		catch (McpException|ValidationException|AccessDeniedException $exception)
		{
			throw McpErrorFormatter::format($exception);
		}
	}

	public function canList(int $userId, ?RequestSubjectDto $subject): bool
	{
		return self::isBiAvailable();
	}

	public function canRun(int $userId, ?RequestSubjectDto $subject): bool
	{
		if (!self::isBiAvailable())
		{
			return false;
		}

		SupersetInitializer::initializeOrCheckSupersetStatus();

		return true;
	}
}
