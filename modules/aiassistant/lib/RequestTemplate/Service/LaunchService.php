<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Service;

use Bitrix\AiAssistant\RequestTemplate\Access\VisibilityScope;
use Bitrix\AiAssistant\RequestTemplate\Enum\ErrorCode;
use Bitrix\AiAssistant\RequestTemplate\Model\RequestTemplateTable;
use Bitrix\AiAssistant\RequestTemplate\Repository\UsageRepository;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * The counting of a launch of a catalog record.
 *
 * A launch arrives as the triple of the contract - key, type and version - and the triple is held
 * against the record before anything is written: the message that carries it can be an old one, and
 * a run counted for a text the user never saw would distort both sections of the picker.
 *
 * The transport is not wired here: the method is ready to be called from
 * Core\Service\RequestTemplateParser::confirm(), which lives in a branch of its own (MR !12870).
 */
final class LaunchService
{
	private readonly VisibilityScope $visibilityScope;
	private readonly UsageRepository $usageRepository;

	public function __construct(
		?VisibilityScope $visibilityScope = null,
		?UsageRepository $usageRepository = null,
	)
	{
		$this->visibilityScope = $visibilityScope ?? new VisibilityScope();
		$this->usageRepository = $usageRepository ?? new UsageRepository($this->visibilityScope);
	}

	/**
	 * @param string $id TEMPLATE_KEY of the record, the id the launch contract knows it by
	 * @param string $type the value of {@see \Bitrix\AiAssistant\RequestTemplate\Enum\TemplateType}
	 *                     the caller believes the record has
	 */
	public function registerLaunch(int $userId, string $id, string $type, int $version): Result
	{
		$result = new Result();

		if ($userId < 1)
		{
			return $result->addError(ErrorCode::AccessDenied->toError());
		}

		if ($id === '')
		{
			return $result->addError(ErrorCode::ItemNotFound->toError());
		}

		$record = $this->findVisibleRecord($userId, $id);
		if ($record === null)
		{
			return $result->addError(ErrorCode::ItemNotFound->toError());
		}

		// The record is there and the user may see it, so what is left is the record having moved
		// on since the message was written. The contract has no code for that (ADR 5).
		if ((string)$record['TYPE'] !== $type || (int)$record['VERSION'] !== $version)
		{
			return $result->addError(ErrorCode::AccessDenied->toError());
		}

		$registered = $this->usageRepository->registerRun($userId, $id, new DateTime());
		if (!$registered->isSuccess())
		{
			return $result->addErrors($registered->getErrors());
		}

		return $result->setData(['id' => $id, 'type' => $type, 'version' => $version]);
	}

	/**
	 * The record is read here and not through TemplateRepository: that one answers with a text and
	 * drops a record that carries none in the language of the caller, while a launch is counted
	 * whatever language the record is going to be read in.
	 *
	 * @return array<string, mixed>|null
	 */
	private function findVisibleRecord(int $userId, string $key): ?array
	{
		$row = RequestTemplateTable::query()
			->setSelect(['TYPE', 'VERSION'])
			->where('TEMPLATE_KEY', $key)
			->where($this->visibilityScope->buildCondition($userId))
			->setLimit(1)
			->fetch()
		;

		return $row === false ? null : $row;
	}
}
