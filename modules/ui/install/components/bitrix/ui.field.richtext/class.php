<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Main\Component\BaseUfComponent;
use Bitrix\UI\Format\BBCode\Converter;
use Bitrix\UI\UserField\Types\RichTextType;

class RichTextUfComponent extends BaseUfComponent
{
	public const FILE_CONFIG_PARAMETER = 'richTextFileConfig';

	public static function supportsFileSettings(mixed $entityId): bool
	{
		return is_string($entityId)
			&& preg_match('/^CRM_(?:LEAD|DEAL|CONTACT|COMPANY|QUOTE|[1-9][0-9]*)$/D', $entityId) === 1;
	}

	public static function prepareEditorFileConfig(mixed $fieldConfig, int $valueIndex): ?array
	{
		if (!is_array($fieldConfig) || ($fieldConfig['mode'] ?? null) === 'legacy')
		{
			return null;
		}

		$version = self::canonicalInteger($fieldConfig['version'] ?? null);
		$maxFileCount = self::canonicalInteger($fieldConfig['maxFileCount'] ?? null);
		$identity = $fieldConfig['fieldIdentity'] ?? null;
		$mode = $fieldConfig['mode'] ?? null;
		$presentations = $fieldConfig['presentations'] ?? ($mode === 'upload' ? [] : null);
		if (
			$version !== 1
			|| !in_array($mode, ['upload', 'maintenance'], true)
			|| $maxFileCount === null || $maxFileCount < 1
			|| !is_array($identity)
			|| !is_array($presentations)
			|| $valueIndex < 0
		)
		{
			return null;
		}

		$entityTypeId = self::canonicalInteger($identity['entityTypeId'] ?? null);
		$ufId = self::canonicalInteger($identity['ufId'] ?? null);
		$itemId = $identity['itemId'] ?? null;
		if ($itemId === '')
		{
			$itemId = null;
		}
		if ($itemId !== null)
		{
			$itemId = self::canonicalInteger($itemId);
		}
		if (
			$entityTypeId === null || $entityTypeId < 1
			|| $ufId === null || $ufId < 1
			|| !is_string($identity['fieldName'] ?? null)
			|| $identity['fieldName'] === ''
			|| ($itemId !== null && $itemId < 1)
			|| (array_key_exists('itemId', $identity)
				&& $identity['itemId'] !== null
				&& $identity['itemId'] !== ''
				&& $itemId === null)
		)
		{
			return null;
		}

		$presentation = null;
		$seen = [];
		foreach ($presentations as $row)
		{
			if (!is_array($row))
			{
				return null;
			}

			$rowIndex = self::canonicalInteger($row['valueIndex'] ?? null);
			if ($rowIndex === null || $rowIndex < 0 || isset($seen[$rowIndex]))
			{
				return null;
			}
			$seen[$rowIndex] = true;
			if ($rowIndex !== $valueIndex)
			{
				continue;
			}

			$files = array_key_exists('files', $row) ? $row['files'] : [];
			if ($files instanceof \JsonSerializable)
			{
				$files = $files->jsonSerialize();
			}
			if (!is_array($files) || !array_is_list($files))
			{
				return null;
			}
			foreach ($files as &$file)
			{
				if (!is_array($file))
				{
					continue;
				}
				foreach (['isImage', 'isVideo', 'treatImageAsFile'] as $flag)
				{
					$file[$flag] = ($file[$flag] ?? null) === true || ($file[$flag] ?? null) === 'true';
				}
			}
			unset($file);
			$presentation = ['files' => $files];
		}

		if ($presentation === null)
		{
			if ($mode !== 'upload')
			{
				return null;
			}

			$presentation = ['files' => []];
		}

		$result = [
			'version' => $version,
			'mode' => $mode,
			'fieldIdentity' => [
				'entityTypeId' => $entityTypeId,
				'ufId' => $ufId,
				'fieldName' => $identity['fieldName'],
				'itemId' => $itemId,
				'valueIndex' => $valueIndex,
			],
			'presentation' => $presentation,
			'maxFileCount' => $maxFileCount,
		];

		if ($mode === 'upload')
		{
			$uploader = $fieldConfig['uploader'] ?? null;
			$selection = $fieldConfig['selection'] ?? null;
			$proofFields = $fieldConfig['proofFields'] ?? null;
			if (
				!is_array($uploader)
				|| !is_string($uploader['controller'] ?? null)
				|| $uploader['controller'] === ''
				|| !is_array($uploader['controllerOptions'] ?? null)
				|| !is_string($uploader['controllerOptions']['signedScope'] ?? null)
				|| $uploader['controllerOptions']['signedScope'] === ''
				|| !is_array($selection)
				|| !is_string($selection['action'] ?? null)
				|| $selection['action'] === ''
				|| !is_string($selection['signedScope'] ?? null)
				|| $selection['signedScope'] === ''
				|| !is_array($proofFields)
				|| !is_string($proofFields['scope'] ?? null)
				|| $proofFields['scope'] === ''
				|| !is_string($proofFields['proofs'] ?? null)
				|| $proofFields['proofs'] === ''
			)
			{
				return null;
			}

			$result['uploader'] = $uploader;
			$result['selection'] = $selection;
			$result['proofFields'] = $proofFields;
		}

		return $result;
	}

	public static function renderViewValue(string $value, ?array $fileConfig): string
	{
		$files = $fileConfig['presentation']['files'] ?? null;
		if (!is_array($files) || $files === [])
		{
			return Converter::toHtml($value);
		}

		$markupById = [];
		foreach ($files as $file)
		{
			if (!is_array($file))
			{
				continue;
			}
			$id = (string)($file['serverFileId'] ?? '');
			if (preg_match('/^[1-9][0-9]*$/D', $id) === 1)
			{
				$markupById[$id] = self::renderViewFile($file);
			}
		}
		if ($markupById === [])
		{
			return Converter::toHtml($value);
		}

		do
		{
			$prefix = 'UiRichTextDisk' . bin2hex(random_bytes(12)) . 'Marker';
		}
		while (str_contains($value, $prefix));

		$replacements = [];
		$index = 0;
		$protected = preg_replace_callback(
			'/\[disk\s+(?:file\s+)?[^\]]+\]/i',
			static function (array $match) use ($markupById, $prefix, &$replacements, &$index): string {
				if (preg_match('/(?:^|\s)id\s*=\s*([1-9][0-9]*)(?=\s|\])/i', $match[0], $idMatch) !== 1)
				{
					return $match[0];
				}
				$id = $idMatch[1];
				if (!isset($markupById[$id]))
				{
					return $match[0];
				}
				$marker = $prefix . $index++;
				$replacements[$marker] = $markupById[$id];

				return $marker;
			},
			$value,
		);
		$html = Converter::toHtml($protected ?? $value);
		if ($replacements === [])
		{
			return $html;
		}

		$chunks = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
		if ($chunks === false)
		{
			return '';
		}
		foreach ($chunks as $chunkIndex => $chunk)
		{
			if ($chunkIndex % 2 === 0)
			{
				$chunks[$chunkIndex] = strtr($chunk, $replacements);
			}
		}

		return implode('', $chunks);
	}

	private static function renderViewFile(array $file): string
	{
		$name = $file['name'] ?? null;
		$url = $file['downloadUrl'] ?? null;
		if (!is_string($name) || $name === '' || !self::isSafeFileUrl($url))
		{
			return '';
		}

		$name = htmlspecialcharsbx($name);
		$attributes = ' href="' . htmlspecialcharsbx($url) . '"';
		$viewerAttrs = $file['viewerAttrs'] ?? null;
		if (is_array($viewerAttrs))
		{
			$attributes .= ' data-viewer="true"';
			foreach (['viewerType', 'src', 'title', 'objectId', 'attachedObjectId', 'unifiedLink'] as $key)
			{
				$value = $viewerAttrs[$key] ?? null;
				if (!is_scalar($value))
				{
					continue;
				}
				if (in_array($key, ['src', 'unifiedLink'], true) && !self::isSafeFileUrl((string)$value))
				{
					continue;
				}
				$dataName = strtolower((string)preg_replace('/[A-Z]/', '-$0', $key));
				$attributes .= ' data-' . $dataName . '="' . htmlspecialcharsbx((string)$value) . '"';
			}
		}
		$imageUrl = $file['serverPreviewUrl'] ?? null;
		if (($file['isImage'] ?? false) && self::isSafeFileUrl($imageUrl))
		{
			return '<a' . $attributes . '><img src="' . htmlspecialcharsbx($imageUrl) . '" alt="' . $name . '"></a>';
		}

		return '<a' . $attributes . '>' . $name . '</a>';
	}

	private static function isSafeFileUrl(mixed $url): bool
	{
		if (!is_string($url) || $url === '' || preg_match('/[\x00-\x1f\x7f]/', $url) === 1)
		{
			return false;
		}
		if (str_starts_with($url, '/'))
		{
			return !str_starts_with($url, '//');
		}

		return in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
	}

	private static function canonicalInteger(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value;
		}
		if (!is_string($value) || !preg_match('/^(0|[1-9][0-9]*)$/D', $value))
		{
			return null;
		}

		$number = filter_var($value, FILTER_VALIDATE_INT);

		return $number === false ? null : $number;
	}

	protected static function getUserTypeId(): string
	{
		return RichTextType::USER_TYPE_ID;
	}
}
