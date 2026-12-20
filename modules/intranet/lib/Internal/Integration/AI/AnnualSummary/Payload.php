<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\AI\AnnualSummary;

use Bitrix\AI\Payload\Text;
use Bitrix\AI\Prompt\Role;
use Bitrix\Main\Web\Json;

final class Payload extends Text
{
	public function __construct(private readonly RequestInterface $request)
	{
		parent::__construct($request->getUserPrompt());
		$this->role = Role::createRuntime($request->getSystemPrompt());
		$this->setCost(0);
	}

	public function getRequest(): RequestInterface
	{
		return $this->request;
	}

	public function getData(): string
	{
		return $this->payload;
	}

	public function getRole(): ?Role
	{
		return $this->role;
	}

	public function getJsonSchema(): array
	{
		return $this->request->getResponseSchema();
	}

	public function pack(): string
	{
		return Json::encode([
			'items' => $this->request->getItems(),
			'system' => $this->request->getSystemPrompt(),
			'user' => $this->getData(),
			'parameters' => $this->request->getParameters(),
			'schema' => $this->getJsonSchema(),
			'prediction' => $this->request->isPrediction(),
		]);
	}

	public static function unpack(string $packedData): ?static
	{
		$data = Json::decode($packedData);

		return new self(new Request(
			$data['items'],
			$data['system'],
			$data['user'],
			$data['parameters'],
			$data['schema'],
			$data['prediction'],
		));
	}
}
