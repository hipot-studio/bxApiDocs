<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\Sender;

use Bitrix\Fileman\Block\Editor;
use Bitrix\Fileman\Block\EditorMail;
use Bitrix\Main\Loader;
use Bitrix\Main\Web\DOM\Document;
use Bitrix\Main\Web\DOM\StyleInliner;
use Bitrix\Sender\Integration\Bitrix24\Service;
use Bitrix\Sender\Integration\Crm\Connectors\Helper;
use Bitrix\Sender\PostingRecipientTable;

final class EmailTemplateBuilder
{
	public const MESSAGE_MARKER = '#MESSAGE_TEXT#';

	private const TRANSPORT_CODES = ['UNSUBSCRIBE_LINK', 'CONSENT_LINK', 'EMAIL_TO'];

	public function build(string $templateContent, string $htmlText, string $signatureHtml): string
	{
		$senderCodes = $this->getSenderCodes();

		$document = new Document();
		$document->loadHTML($templateContent);
		$this->removeLinksWithCodes($document, $senderCodes);
		StyleInliner::inlineDocument($document);
		$html = str_replace($senderCodes, '', $document->saveHTML());

		$html = $this->prepareForMail($html);

		return $this->insertText($html, $this->extractBody($htmlText), $signatureHtml);
	}

	/**
	 * @return string[]
	 */
	private function getSenderCodes(): array
	{
		if (!Loader::includeModule('sender'))
		{
			return [];
		}

		$codes = self::TRANSPORT_CODES;
		$groups = array_merge(
			PostingRecipientTable::getPersonalizeList(),
			Helper::getPersonalizeFieldsFromConnectors(),
		);
		foreach ($groups as $group)
		{
			$codes[] = $group['CODE'] ?? null;
			foreach ((array)($group['ITEMS'] ?? []) as $item)
			{
				$codes[] = $item['CODE'] ?? null;
			}
		}

		$codes = array_diff(array_filter($codes, 'is_string'), ['', trim(self::MESSAGE_MARKER, '#')]);
		$codes = array_map(static fn(string $code): string => '#' . $code . '#', array_unique($codes));
		// Composite codes like #CONTACT.NAME##LEAD.TITLE# must be removed before their parts.
		usort($codes, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

		return $codes;
	}

	private function removeLinksWithCodes(Document $document, array $codes): void
	{
		foreach ($document->querySelectorAll('a') as $link)
		{
			$href = (string)$link->getAttribute('href');
			if (str_replace($codes, '', $href) !== $href)
			{
				$link->getParentNode()?->removeChild($link);
			}
		}
	}

	private function prepareForMail(string $html): string
	{
		if (!Loader::includeModule('fileman'))
		{
			return $html;
		}

		if (Loader::includeModule('sender') && Service::isCloud())
		{
			$html = (string)EditorMail::removePhpFromHtml($html);
		}

		return Editor::replaceCharset($html, SITE_CHARSET, true) ?: $html;
	}

	private function extractBody(string $htmlText): string
	{
		if (preg_match('/<body\b[^>]*>(.*?)(?:<\/body>|$)/is', $htmlText, $matches))
		{
			return $matches[1];
		}

		return $htmlText;
	}

	private function insertText(string $html, string $text, string $signature): string
	{
		$lastMarkerPosition = strrpos($html, self::MESSAGE_MARKER);
		if ($lastMarkerPosition !== false)
		{
			return str_replace(self::MESSAGE_MARKER, $text, substr($html, 0, $lastMarkerPosition))
				. $text . $signature
				. substr($html, $lastMarkerPosition + strlen(self::MESSAGE_MARKER))
			;
		}

		$bodyEndPosition = strripos($html, '</body>');
		if ($bodyEndPosition !== false)
		{
			return substr_replace($html, $signature, $bodyEndPosition, 0);
		}

		return $html . $signature;
	}
}
