<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Entity\Marketing\Banner;

/**
 * What a banner shows and what its button does. A text banner has a title, a button and an optional
 * description; an image banner has the address of its picture and a description for accessibility. Each
 * field is a string or a dictionary of strings by language, as the manifest states it.
 */
final readonly class BannerContent
{
	public const KIND_TEXT = 'text';
	public const KIND_IMAGE = 'image';

	public const ACTION_TASKS_CREATE = 'tasks.create';
	public const ACTION_INTRANET_INVITE = 'intranet.invite';
	public const ACTION_MORE_GO_TO_WEB = 'more.goToWeb';

	/**
	 * @param string $kind self::KIND_*
	 * @param array<string, string|array<string, string>> $fields name => string or language => string
	 * @param string|array{type: string, url: string} $action
	 */
	public function __construct(
		public string $kind,
		public array $fields,
		public string|array $action,
	)
	{
	}

	/**
	 * The fields in the language, null when any of them has no text in it: a banner half in another
	 * language is not shown.
	 *
	 * @return array<string, string>|null
	 */
	public function localized(string $languageId): ?array
	{
		$localized = [];
		foreach ($this->fields as $name => $value)
		{
			$text = is_array($value) ? ($value[$languageId] ?? null) : $value;
			if ($text === null)
			{
				return null;
			}

			$localized[$name] = $text;
		}

		return $localized;
	}
}
