<?php

namespace Bitrix\Sign\Ui\DocumentList;

use Bitrix\Main\Web\Json;

final class FolderPeopleStackTemplate
{
	/**
	 * Renders data for a folder people stack.
	 */
	public function render(
		mixed $people,
		int $total,
		int $folderId,
		string $category,
		string $title = '',
	): string
	{
		$cleanPeople = [];
		foreach ((is_array($people) ? $people : []) as $person)
		{
			if (!is_array($person))
			{
				continue;
			}

			$cleanPeople[] = [
				'id' => (int)($person['id'] ?? 0),
				'name' => (string)($person['name'] ?? ''),
				'photo' => $this->sanitizePhotoUrl((string)($person['photo'] ?? '')),
			];
		}

		if (empty($cleanPeople))
		{
			return '';
		}

		return '<span'
			. ' class="sign-safe-folder-people-stack"'
			. ' data-people="' . htmlspecialcharsbx(Json::encode($cleanPeople)) . '"'
			. ' data-total="' . max(count($cleanPeople), $total) . '"'
			. ' data-folder-id="' . $folderId . '"'
			. ' data-category="' . htmlspecialcharsbx($category) . '"'
			. ' data-title="' . htmlspecialcharsbx($title) . '"'
			. '></span>'
		;
	}

	private function sanitizePhotoUrl(string $photoUrl): string
	{
		if ($photoUrl === '')
		{
			return '';
		}

		$parts = parse_url($photoUrl);
		if ($parts === false)
		{
			return '';
		}

		$scheme = strtolower((string)($parts['scheme'] ?? ''));
		$host = (string)($parts['host'] ?? '');

		if ($scheme === '' && $host === '')
		{
			return $photoUrl;
		}

		if (!in_array($scheme, ['http', 'https'], true) || $host === '')
		{
			return '';
		}

		return $photoUrl;
	}
}
