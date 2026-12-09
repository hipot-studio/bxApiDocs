<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\Im;

use Bitrix\Bizproc\Public\Service\Analytics\EditorLink;
use Bitrix\Bizproc\Public\Service\Analytics\EntryPoint;
use Bitrix\Bizproc\Workflow\Template\AgentOwnedMetadata;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateDraftTable;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

class TemplatePublicationRequestNotification
{
	public const NOTIFY_EVENT = 'template_publication_request';

	public function notify(int $templateId, int $authorId, int $recipientId, string $comment): bool
	{
		if (!Loader::includeModule('im'))
		{
			return false;
		}

		$row = WorkflowTemplateTable::query()
			->setSelect(['NAME'])
			->where('ID', $templateId)
			->whereNull('SYSTEM_CODE')
			->fetch()
		;
		if (!$row)
		{
			return false;
		}

		$name = (string)$row['NAME'];
		$draft = WorkflowTemplateDraftTable::getLatestDraftWithDataByTemplateId($templateId);
		$draftData = $draft['TEMPLATE_DATA'] ?? [];
		if (
			is_array($draftData)
			&& AgentOwnedMetadata::isFieldOwned(
				$draftData,
				AgentOwnedMetadata::FIELD_NAME,
				WorkflowTemplateDraftTable::hasRestoredMetadata($draft),
			)
			&& isset($draftData['NAME'])
		)
		{
			$name = (string)$draftData['NAME'];
		}

		$link = '[url=' . EditorLink::url(EntryPoint::PublicationRequest, ['ID' => $templateId]) . ']'
			. self::escapeText($name)
			. '[/url]';
		$comment = trim($comment);
		$comment = self::escapeText($comment);
		$author = \Bitrix\Im\V2\Message\Text\BbCode\User::build($authorId)->compile();

		return $this->send([
			'MESSAGE_TYPE' => IM_MESSAGE_SYSTEM,
			'NOTIFY_TYPE' => IM_NOTIFY_FROM,
			'FROM_USER_ID' => $authorId,
			'TO_USER_ID' => $recipientId,
			'NOTIFY_MODULE' => 'bizproc',
			'NOTIFY_EVENT' => self::NOTIFY_EVENT,
			'MESSAGE' => static function (?string $languageId = null) use ($author, $link, $comment): string {
				$message = Loc::getMessage(
					'BIZPROC_TEMPLATE_PUBLICATION_REQUEST_MESSAGE',
					['#AUTHOR#' => $author, '#TEMPLATE#' => $link],
					$languageId,
				);
				if ($comment !== '')
				{
					$message .= "\n\n" . Loc::getMessage(
						'BIZPROC_TEMPLATE_PUBLICATION_REQUEST_COMMENT',
						['#COMMENT#' => $comment],
						$languageId,
					);
				}

				return $message;
			},
		]);
	}

	protected function send(array $fields): bool
	{
		return \CIMNotify::Add($fields) !== false;
	}

	private static function escapeText(string $text): string
	{
		return str_replace(
			['[', ']'],
			['&#91;', '&#93;'],
			htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
		);
	}
}
