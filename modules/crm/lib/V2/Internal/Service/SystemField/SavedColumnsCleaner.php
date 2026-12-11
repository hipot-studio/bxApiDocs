<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Grid\Options;
use CUserOptions;

/**
 * Takes the system fields closed to the reader out of the set of the visible columns saved for a grid
 * (API-10).
 *
 * This is the one place of the whole set that writes into the saved state of a user, and it writes the
 * columns only. The presets of the filter and the saved sorting are left where they are (decision 56):
 * the defence over them stands on the side of the reading, where {@see ListRequestSanitizer} drops the
 * conditions and the keys of a closed field out of every request, while a cleaning of the state is
 * irreversible - the storage of the settings keeps no history - and guarantees nothing anyway, because
 * a condition can be saved past the interface. The set of the columns is the exception: it changes
 * nothing in the selection, but a column nothing may fill is an empty column in front of the reader.
 *
 * The mechanism of the restrictions of the tariff is not reused, although it cleans the same state:
 * it leaves a field in the list of the available ones under a lock, looks at the first key of the
 * sorting only and forces a sorting of its own over the rest, and one of the lists does not connect it
 * at all.
 *
 * Whose state is written and whose availability is asked are two different questions, and the answer to
 * the first one is the current user of the request: the state of a grid belongs to whoever opened it,
 * and {@see \CGridOptions} reads and writes it about them. The reader is passed in because the surfaces
 * that assemble a list for somebody else - the export of a report, a page rendered by a job - ask the
 * availability about that somebody. A caller cleaning the state of one user against the availability of
 * another would be asking for two different people at once, and there is no such caller.
 *
 * @internal
 */
final class SavedColumnsCleaner
{
	private readonly SurfaceAvailability $availability;

	public function __construct(?SurfaceAvailability $availability = null)
	{
		$this->availability = $availability ?? ServiceLocator::getInstance()->get(SurfaceAvailability::class);
	}

	/**
	 * Drops the closed system fields out of the columns saved for this grid, keeping the order of the
	 * rest. Nothing is written where there is nothing to drop. `null` in $categoryIds means the pipeline
	 * is not known and asks for the union over every pipeline of the entity type, the way API-08 has it.
	 *
	 * The set is written by {@see \CGridOptions::SetVisibleColumns()} and by nothing else. That method
	 * saves on its own - it re-reads the personal option, replaces the columns of the current view in it
	 * and writes it back - so the sorting and the rest of a personal view survive the write untouched.
	 * Calling `save()` after it would undo the whole thing instead of confirming it: `save()` writes the
	 * snapshot the object was built from, and `SetVisibleColumns()` does not put the new columns into
	 * that snapshot.
	 *
	 * A view the user has no personal copy of is not written at all. Such a view is the common one of
	 * the grid ({@see \CGridOptions::SetDefaultView()}), inherited only while the personal option lacks
	 * it: the write would create a personal view of the columns alone, dropping the sorting, the size of
	 * the page and the names of the common view and cutting the user off from its later changes. The
	 * closed column is not shown there anyway - the grid has no header for it.
	 *
	 * The columns are matched by the name of the field and not by the case it is saved in: the state is
	 * written with whatever the request carried ({@see \CGridOptions::SetVisibleColumns()} validates
	 * nothing), while the grid shows a column under the name of its own schema. A column left behind
	 * because it was saved in another case is a column the cleaning of API-10 silently misses.
	 *
	 * @param int[]|null $categoryIds
	 */
	public function cleanColumns(string $gridId, EntityType $entityType, ?array $categoryIds, int $readerId): void
	{
		$closed = $this->availability->unavailableNames(
			$entityType,
			$categoryIds,
			$readerId,
			NameDictionary::GridColumn,
		);
		if ($closed === [])
		{
			return;
		}

		$closedNames = array_fill_keys(array_map('mb_strtoupper', $closed), true);
		$options = new Options($gridId);
		$saved = $options->getVisibleColumns();
		$kept = array_values(array_filter(
			$saved,
			static fn ($column): bool => !isset($closedNames[mb_strtoupper((string)$column)]),
		));
		if (count($kept) === count($saved) || !$this->isViewPersonal($gridId, $options))
		{
			return;
		}

		$options->setVisibleColumns($kept);
	}

	private function isViewPersonal(string $gridId, Options $options): bool
	{
		$currentView = (string)($options->getOptions()['current_view'] ?? '');
		$personal = CUserOptions::GetOption('main.interface.grid', $gridId, []);

		return is_array($personal) && isset($personal['views'][$currentView]);
	}
}
