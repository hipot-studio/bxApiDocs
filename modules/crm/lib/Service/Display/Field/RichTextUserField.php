<?php

namespace Bitrix\Crm\Service\Display\Field;

use Bitrix\Crm\Format\TextHelper;
use Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskValueParseResult;
use Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskValueParser;
use Bitrix\Crm\Service\Display\Options;
use Bitrix\UI\Format\BBCode\Converter;

class RichTextUserField extends BaseSimpleField
{
	public const TYPE = 'rich_text';
	private array $presentations = [];

	public function setPresentation(int $itemId, int $valueIndex, DiskValueParseResult $parsed, array $files): void
	{
		$this->presentations[$itemId][$valueIndex] = [$parsed, $files];
	}

	public function clearPresentations(): void
	{
		$this->presentations = [];
	}

	protected function getFormattedValueForKanban($fieldValue, int $itemId, Options $displayOptions)
	{
		return $this->renderValues($fieldValue, $itemId, $displayOptions);
	}

	protected function getFormattedValueForGrid($fieldValue, int $itemId, Options $displayOptions)
	{
		return $this->renderValues($fieldValue, $itemId, $displayOptions);
	}

	protected function renderValues($fieldValue, int $itemId, Options $displayOptions)
	{
		if ($this->isMultiple() && is_array($fieldValue))
		{
			$result = [];
			foreach (array_values($fieldValue) as $valueIndex => $value)
			{
				$rendered = $this->renderValue($value, $itemId, $valueIndex, $displayOptions);
				if ($rendered !== '')
				{
					$result[] = $rendered;
				}
			}

			return $result;
		}

		return $this->renderValue($fieldValue, $itemId, 0, $displayOptions);
	}

	protected function renderSingleValue($fieldValue, int $itemId, Options $displayOptions): string
	{
		return $this->renderValue($fieldValue, $itemId, 0, $displayOptions);
	}

	private function renderValue($fieldValue, int $itemId, int $valueIndex, Options $displayOptions): string
	{
		if ($this->isMobileContext())
		{
			$value = parent::renderSingleValue($fieldValue, $itemId, $displayOptions);

			return TextHelper::removeParagraphs($value);
		}

		if (!is_scalar($fieldValue))
		{
			return '';
		}

		$value = (string)$fieldValue;
		if ($value === '')
		{
			return '';
		}

		if ($this->isExportContext())
		{
			return htmlspecialcharsback($value);
		}

		if (stripos($value, '[disk') === false)
		{
			$html = Converter::toHtml(htmlspecialcharsback($value));
		}
		else
		{
			[$parsed, $files] = $this->presentations[$itemId][$valueIndex]
				?? [DiskValueParser::parseCached($value), []];
			$html = $this->renderFileNodes($parsed, $files);
		}
		if (preg_match('/\[p\b/i', htmlspecialcharsback($value)) === 1)
		{
			$html = "<div class='crm-bbcode-container --{$this->getContext()}'>{$html}</div>";
		}

		$this->setWasRenderedAsHtml(true);

		return $html;
	}

	private function renderFileNodes(DiskValueParseResult $parsed, array $files): string
	{
		if ($parsed->nodes === [])
		{
			return Converter::toHtml(htmlspecialcharsback($parsed->value));
		}

		do
		{
			$prefix = 'CrmRichTextDisk' . bin2hex(random_bytes(12)) . 'Marker';
		}
		while (str_contains($parsed->value, $prefix));

		$parts = [];
		$replacements = [];
		$offset = 0;
		foreach ($parsed->nodes as $index => $node)
		{
			$marker = $prefix . $index;
			$parts[] = substr($parsed->value, $offset, $node->offset - $offset);
			$parts[] = $marker;
			$replacements[$marker] = $this->renderFile($files[$node->fileId] ?? null);
			$offset = $node->offset + $node->length;
		}
		$parts[] = substr($parsed->value, $offset);
		$html = Converter::toHtml(htmlspecialcharsback(implode('', $parts)));
		$chunks = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
		if ($chunks === false)
		{
			return '';
		}
		foreach ($chunks as $index => $chunk)
		{
			if ($index % 2 === 0)
			{
				$chunks[$index] = strtr($chunk, $replacements);
			}
		}

		return str_replace(array_keys($replacements), '', implode('', $chunks));
	}

	private function renderFile(?array $file): string
	{
		if ($file === null)
		{
			return '';
		}
		$url = htmlspecialcharsbx($file['url']);
		$name = htmlspecialcharsbx($file['name']);
		if ($file['image'])
		{
			return '<img src="' . $url . '" alt="' . $name . '">';
		}

		return '<a href="' . $url . '">' . $name . '</a>';
	}
}
