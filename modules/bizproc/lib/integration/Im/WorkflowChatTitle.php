<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\Im;

use Bitrix\Main\Localization\Loc;

/**
 * The name of the chat of a process: the template the process runs by and the document it runs on, the way
 * a member of the chat knows the process from the list of processes.
 *
 * The name is given once, when the chat is created, and is not followed afterwards: the types of documents
 * have no common event of a renaming.
 */
final class WorkflowChatTitle
{
	/** The length im keeps of the title of a chat; the name is cut here so it is cut the way it reads best. */
	public const MAX_LENGTH = 255;

	private const ELLIPSIS = '…';

	/**
	 * @param array $state the state of the process as {@see \CBPStateService::getWorkflowStateInfo()} gives it
	 */
	public static function fromState(array $state): string
	{
		$title = self::compose(
			trim((string)($state['WORKFLOW_TEMPLATE_NAME'] ?? '')),
			self::getDocumentName($state['DOCUMENT_ID'] ?? null),
		);

		if ($title !== '')
		{
			return $title;
		}

		return self::cut(trim((string)($state['STATE_TITLE'] ?? '')), self::MAX_LENGTH);
	}

	/**
	 * The template and the document joined by the phrase of the module. Whatever has to go to keep within
	 * the length of im goes from the name of the document first; the name of the template is cut only when
	 * it does not fit by itself, and then the document is left out.
	 */
	public static function compose(string $templateName, string $documentName): string
	{
		$templateName = trim($templateName);
		$documentName = trim($documentName);

		if ($templateName === '' || $documentName === '')
		{
			return self::cut($templateName !== '' ? $templateName : $documentName, self::MAX_LENGTH);
		}

		$title = self::format($templateName, $documentName);
		if (mb_strlen($title) <= self::MAX_LENGTH)
		{
			return $title;
		}

		$roomForDocument = self::MAX_LENGTH - mb_strlen(self::format($templateName, ''));
		if ($roomForDocument <= mb_strlen(self::ELLIPSIS))
		{
			return self::cut($templateName, self::MAX_LENGTH);
		}

		return self::format($templateName, self::cut($documentName, $roomForDocument));
	}

	private static function format(string $templateName, string $documentName): string
	{
		$title = Loc::getMessage('BIZPROC_IM_WORKFLOW_CHAT_TITLE', [
			'#TEMPLATE#' => $templateName,
			'#DOCUMENT#' => $documentName,
		]);

		return $title ?? ($templateName . ': ' . $documentName);
	}

	private static function cut(string $text, int $length): string
	{
		if (mb_strlen($text) <= $length)
		{
			return $text;
		}

		return rtrim(mb_substr($text, 0, $length - mb_strlen(self::ELLIPSIS))) . self::ELLIPSIS;
	}

	/**
	 * The name of the document as the list of processes shows it, on one line. A document its service cannot
	 * name, or a service that fails, gives no name: the chat is then named by the template alone.
	 */
	private static function getDocumentName(mixed $documentId): string
	{
		if (!is_array($documentId))
		{
			return '';
		}

		try
		{
			$documentName = \CBPRuntime::getRuntime()->getDocumentService()->getDocumentName($documentId);
		}
		catch (\Throwable)
		{
			return '';
		}

		if (!\CBPHelper::hasStringRepresentation($documentName))
		{
			return '';
		}

		$documentName = html_entity_decode((string)$documentName, ENT_QUOTES | ENT_HTML5, 'UTF-8');

		return trim((string)preg_replace('/\s+/u', ' ', $documentName));
	}
}
