<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Controller\Connection;

use Bitrix\BIConnector\Infrastructure\Rest\Controller\AbstractDataConnectionController;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\SkillDto;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection\SkillSectionDto;
use Bitrix\BIConnector\Infrastructure\Rest\Request\DataConnection\GetSkillRequest;
use Bitrix\BIConnector\Public\Provider\DataConnectionProvider;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;

#[DtoType(SkillDto::class)]
final class Skill extends AbstractDataConnectionController
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_SKILL_GET_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[McpTool(
		toolSetCode: 'bi_data_connection',
		nameOverride: 'get_data_connection_skill',
		descriptionOverride: 'Read the native BI data connection instructions or a requested section.',
	)]
	public function getAction(GetSkillRequest $request): ArrayResponse
	{
		$result = (new DataConnectionProvider())->skill(
			$this->getCallerContext(), $request->section, $request->language,
		);
		if (!$result->isSuccess())
		{
			throw $this->refusal($result);
		}
		$data = $result->getData();
		$dto = new SkillDto();
		$dto->revision = $data['revision'];
		$dto->rules = $data['rules'];
		$dto->sections = new DtoCollection(SkillSectionDto::class);
		foreach ($data['sections'] as $item)
		{
			$section = new SkillSectionDto();
			$section->id = $item['id'];
			$section->text = $item['text'];
			$dto->sections->add($section);
		}
		if (array_key_exists('next', $data))
		{
			$dto->next = $data['next'];
		}

		return new ArrayResponse($dto->toArray());
	}
}
