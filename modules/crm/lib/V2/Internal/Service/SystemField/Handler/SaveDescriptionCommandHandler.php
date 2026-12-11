<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField\Handler;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Entity\SystemField\FieldDescription;
use Bitrix\Crm\V2\Internal\Entity\SystemField\SystemFieldKey;
use Bitrix\Crm\V2\Internal\Repository\SystemField\DescriptionRepositoryInterface;
use Bitrix\Crm\V2\Internal\Service\SystemField\Command\SaveDescriptionCommand;
use Bitrix\Crm\V2\Internal\Service\SystemField\DescriptionService;
use Bitrix\Crm\V2\Internal\Service\SystemField\SystemFieldGuard;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;

/**
 * Makes the description of one system field the one the command carries, language by language.
 *
 * A refused command carries exactly one error of
 * {@see \Bitrix\Crm\V2\Internal\Entity\SystemField\SystemFieldError}; a successful one carries
 * `['canonicalName' => string, 'savedLanguages' => string[], 'removedLanguages' => string[]]`. A
 * language that arrived empty and had no description is in neither list: nothing was done to it.
 *
 * Of the three, only the stored languages leave the module today
 * ({@see \Bitrix\Crm\V2\Infrastructure\Controller\SystemFieldDescription::saveAction()}). The canonical
 * name and the removed languages are the groundwork of the panel of all languages (TPL-21), which is not
 * in the product yet, and no client reads them: a form is gone by the time the answer of its save
 * arrives, so nothing here redraws a row of anything.
 *
 * **A switched off item and a reset take the description of the field away entirely**
 * ({@see SaveDescriptionCommand::$removeEveryLanguage}): every language of the level is removed and the
 * texts of the command are not looked at. A client names the languages it was shown - the form names the
 * language of the interface, the panel the active languages of the portal - so removing the named ones
 * alone would leave the others where they were, and the chain of the languages (ALG-02) would go on
 * handing one of them to the very reader whose text was taken away, on the card, in the list, on the tile
 * and in the metadata of REST.
 *
 * **Every language of one command shares one moment of the edit.** The last step of the chain of the
 * language takes the freshest record (ALG-02), so stamping each language with its own moment would make
 * the answer depend on the order the languages were written in - and the order of the keys of an array
 * that came from a form is not something anybody promised.
 *
 * A partial outcome does not exist: the languages are written in one transaction, so either all of them
 * are stored or none. "Saved in part" is a state of a form - one press of its save button starts
 * several independent writes - and not a state of this command.
 *
 * **The article is one per field, not one per language.** The form has one input of it for all the
 * languages and sends the languages an administrator edited, so a request that changed the link "read
 * more" alone names none of them. An article the command gives therefore goes into every language the
 * field is described in, the ones it carries a text for and the rest ({@see self::writeTheArticleAlone()}),
 * and a language described for the first time without an answer about the article takes the article the
 * field already has ({@see self::articleOfTheField()}).
 *
 * @internal
 */
final class SaveDescriptionCommandHandler
{
	/**
	 * The code of a help article is a number of the helpdesk, and the column holds fifty characters of
	 * it. Anything else - an address, a phrase, markup - is not stored at all: a consumer builds the
	 * link "read more" out of this value, and an arbitrary address in it would become an arbitrary link.
	 */
	private const HELP_ARTICLE_CODE_PATTERN = '/^\d{1,50}$/D';

	private readonly SystemFieldGuard $guard;
	private readonly DescriptionRepositoryInterface $repository;
	private readonly DescriptionService $descriptionService;

	public function __construct(
		?SystemFieldGuard $guard = null,
		?DescriptionRepositoryInterface $repository = null,
		?DescriptionService $descriptionService = null,
	)
	{
		$locator = ServiceLocator::getInstance();
		$this->repository = $repository ?? $locator->get(DescriptionRepositoryInterface::class);
		$this->guard = $guard ?? new SystemFieldGuard();
		$this->descriptionService = $descriptionService ?? $locator->get(DescriptionService::class);
	}

	public function __invoke(SaveDescriptionCommand $command): Result
	{
		$check = $this->guard->checkDescriptionWrite(
			$command->entityType,
			$command->categoryId,
			$command->fieldName,
			$command->textsByLanguage,
		);
		if (!$check->isSuccess())
		{
			return $check;
		}

		$canonicalName = (string)$check->getData()[SystemFieldGuard::DATA_KEY_CANONICAL_NAME];
		$key = new SystemFieldKey($command->entityType, $canonicalName);
		$categoryId = $command->categoryId ?? FieldDescription::CATEGORY_ID_ALL;
		$textsByLanguage = (array)$check->getData()[SystemFieldGuard::DATA_KEY_TEXTS_BY_LANGUAGE];

		$updatedTime = new DateTime();
		$updatedBy = Container::getInstance()->getContext()->getUserId();

		$savedLanguages = [];
		$removedLanguages = [];

		$this->writeInTransaction(
			$command->entityType,
			function () use (
				$command,
				$key,
				$categoryId,
				$textsByLanguage,
				$updatedTime,
				$updatedBy,
				&$savedLanguages,
				&$removedLanguages,
			): Result {
				$storedDescriptions = $this->storedDescriptions($key, $categoryId);

				if ($command->removeEveryLanguage)
				{
					foreach (array_keys($storedDescriptions) as $languageId)
					{
						$this->repository->deleteDescription($key, $categoryId, $languageId);
						$removedLanguages[] = $languageId;
					}

					return new Result();
				}

				$articleOfTheField = $this->articleOfTheField($storedDescriptions);

				foreach ($textsByLanguage as $languageId => $text)
				{
					$storedDescription = $storedDescriptions[$languageId] ?? null;

					if ($text === '')
					{
						// A language that was never described is already in the wanted state, and saying
						// it was removed would send the form redrawing a row nothing happened to.
						if ($storedDescription !== null)
						{
							$this->repository->deleteDescription($key, $categoryId, $languageId);
							$removedLanguages[] = $languageId;
						}

						continue;
					}

					$result = $this->repository->saveDescription(new FieldDescription(
						key: $key,
						categoryId: $categoryId,
						languageId: $languageId,
						text: $text,
						helpArticleCode: $this->resolveHelpArticleCode(
							$command,
							$storedDescription,
							$articleOfTheField,
						),
						updatedTime: $updatedTime,
						updatedBy: $updatedBy,
					));
					if (!$result->isSuccess())
					{
						return $result;
					}

					$savedLanguages[] = $languageId;
				}

				// The article belongs to the field and not to a language: the stored languages the command
				// carried no text for take it as well, or the link would differ with the language of the reader.
				return $this->writeTheArticleAlone(
					$command,
					array_diff_key($storedDescriptions, $textsByLanguage),
					$updatedTime,
					$updatedBy,
					$savedLanguages,
				);
			},
		);

		// Called after the commit and never before it: what the service remembers is dropped once the
		// rows the next reader would build an answer from are really there. Without it the description
		// read back inside this very request would answer with the wording it had before the write. The
		// other way out of the boundary drops it as well ({@see self::undo()}).
		$this->descriptionService->reset($command->entityType);

		return (new Result())->setData([
			'canonicalName' => $canonicalName,
			'savedLanguages' => $savedLanguages,
			'removedLanguages' => $removedLanguages,
		]);
	}

	/**
	 * The descriptions of this field at this level, by language.
	 *
	 * They are needed for four answers a write cannot give without them: whether an emptied language had
	 * anything to remove, which article a row keeps when the command leaves the article alone, which
	 * languages an article arriving on its own is written into, and which languages a switched off item
	 * takes away - the one answer no client of the write carries.
	 * The storage returns the batch of the entity type, which is the one read it offers - the table has
	 * no second reader - so the filtering happens here.
	 *
	 * The order is the alphabetical one and not the order of the rows: the answer of a write lists the
	 * languages it stored, and a list assembled in whatever order a database returned its rows in would
	 * differ between two identical writes.
	 *
	 * @return array<string, FieldDescription> languageId => description
	 */
	private function storedDescriptions(SystemFieldKey $key, int $categoryId): array
	{
		$stored = [];
		foreach ($this->repository->getDescriptions($key->entityType) as $description)
		{
			if ($description->categoryId === $categoryId && $description->key->canonicalName === $key->canonicalName)
			{
				$stored[$description->languageId] = $description;
			}
		}

		ksort($stored);

		return $stored;
	}

	/**
	 * The article of the command, written into the stored languages it carried no text for (CMD-02) - all
	 * of them for a command that changed no text at all.
	 *
	 * The form sends the languages an administrator edited, so a request that changed the link "read
	 * more" alone carries none of them. Walking only the languages that arrived would then walk nothing:
	 * the write would answer success and store no article, and the administrator would find the previous
	 * one in the form the next time they opened it. A request that changed a text along with the article
	 * would leave the other languages with the previous one.
	 *
	 * Only the languages that already have a record are touched, and each keeps its own text: the article
	 * lives in a row because a row is per language, and a language nobody described has no row to hold
	 * one. A field described in no language at all is therefore left as it is - there is nowhere to write
	 * the article, and inventing a record for it would give "no description" a second state.
	 *
	 * A value that is not an answer about the article leaves every row alone: `null` is the command saying
	 * nothing, and a malformed value is treated as no answer for the reason
	 * {@see self::resolveHelpArticleCode()} gives. Neither of them reaches the storage, so a request of
	 * that shape stores nothing and lists no language.
	 *
	 * A row already carrying the wanted article is skipped, and stays out of the answer: nothing was done
	 * to it, and the answer of a command is what really happened rather than what was asked for.
	 *
	 * @param array<string, FieldDescription> $storedDescriptions the stored rows to write the article into
	 * @param list<string> $savedLanguages the languages this write stored, appended to
	 */
	private function writeTheArticleAlone(
		SaveDescriptionCommand $command,
		array $storedDescriptions,
		DateTime $updatedTime,
		int $updatedBy,
		array &$savedLanguages,
	): Result
	{
		if (!$this->isAnswerAboutTheArticle($command->helpArticleCode))
		{
			return new Result();
		}

		$helpArticleCode = $command->helpArticleCode === '' ? null : $command->helpArticleCode;

		foreach ($storedDescriptions as $languageId => $storedDescription)
		{
			if ($storedDescription->helpArticleCode === $helpArticleCode)
			{
				continue;
			}

			// The address of the rewrite is the one the record lies at, so a row is never moved by a write
			// that was only ever about the value of one of its columns.
			$result = $this->repository->saveDescription(new FieldDescription(
				key: $storedDescription->key,
				categoryId: $storedDescription->categoryId,
				languageId: $languageId,
				text: $storedDescription->text,
				helpArticleCode: $helpArticleCode,
				updatedTime: $updatedTime,
				updatedBy: $updatedBy,
			));
			if (!$result->isSuccess())
			{
				return $result;
			}

			$savedLanguages[] = $languageId;
		}

		return new Result();
	}

	/**
	 * Whether the command says anything about the article at all: a code of the helpdesk sets it and an
	 * empty string takes it away, while `null` and a value of any other shape are no answer.
	 */
	private function isAnswerAboutTheArticle(?string $givenCode): bool
	{
		if ($givenCode === null)
		{
			return false;
		}

		return $givenCode === '' || preg_match(self::HELP_ARTICLE_CODE_PATTERN, $givenCode) === 1;
	}

	/**
	 * The article the field has: the one of its freshest stored row. The rows of one field carry the same
	 * article; the freshest one decides only for the rows stored before the article became one per field.
	 *
	 * @param array<string, FieldDescription> $storedDescriptions
	 */
	private function articleOfTheField(array $storedDescriptions): ?string
	{
		$freshest = null;
		foreach ($storedDescriptions as $storedDescription)
		{
			if (
				$freshest === null
				|| $storedDescription->updatedTime->getTimestamp() > $freshest->updatedTime->getTimestamp()
			)
			{
				$freshest = $storedDescription;
			}
		}

		return $freshest?->helpArticleCode;
	}

	/**
	 * The article the row is written with: the one the command gave, and no article at all for an empty
	 * string. While the command gives none, the row keeps the one it already had, and a language described
	 * for the first time takes the article of the field.
	 *
	 * A value that is not a code of an article is treated as no answer rather than as an answer: the row
	 * keeps the article it has. Dropping the article instead would let one malformed value take away a
	 * link that works, and storing the value is what the shape of the column forbids - fifty characters
	 * of an address are an address cut in half.
	 */
	private function resolveHelpArticleCode(
		SaveDescriptionCommand $command,
		?FieldDescription $stored,
		?string $articleOfTheField,
	): ?string
	{
		if (!$this->isAnswerAboutTheArticle($command->helpArticleCode))
		{
			return $stored === null ? $articleOfTheField : $stored->helpArticleCode;
		}

		return $command->helpArticleCode === '' ? null : $command->helpArticleCode;
	}

	/**
	 * Runs $write inside a transaction, by the pattern of
	 * {@see SaveAvailabilityCommandHandler::writeInTransaction()}. The boundary is needed because one
	 * command reaches the storage several times - a language is stored, another one is removed - and a
	 * failure halfway through would leave a field described in half of the languages the administrator
	 * sent.
	 *
	 * A write that does not succeed leaves as an exception rather than as a refused result: the refusals
	 * of this command are the closed set of the guard, and dressing a storage failure as one of them
	 * would tell the administrator that the description was rejected when it was not even reached.
	 *
	 * @param callable(): Result $write
	 */
	private function writeInTransaction(EntityType $entityType, callable $write): void
	{
		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$result = $write();
		}
		catch (\Throwable $exception)
		{
			$this->undo($connection, $entityType);

			throw $exception;
		}

		if (!$result->isSuccess())
		{
			$this->undo($connection, $entityType);

			throw new SystemException(implode('; ', $result->getErrorMessages()));
		}

		$connection->commitTransaction();
	}

	/**
	 * Undoes the write of {@see self::writeInTransaction()} and drops the answers built inside it.
	 *
	 * A nested rollback is where the connection stops being quiet: it rolls the savepoint back and then
	 * reports itself as unsupported anyway. By that point the write is already undone, and the complaint
	 * is about the shape of the call rather than about the description.
	 *
	 * What the service holds is dropped after the rollback and not before, by the pattern of
	 * {@see \Bitrix\Crm\V2\Internal\Service\Category\Handler\AbstractCategoryCommandHandler::undo()}: a
	 * rollback restores the rows and nothing else, while a reader that touched the description between
	 * the write and the failure has already built an answer out of the rows it is about to throw away.
	 * That answer does not stay inside this request either - the shared ones are flushed by
	 * {@see \Bitrix\Main\Data\ManagedCache::finalize()}, and a rollback writes no mark that flush would
	 * check, so a text of a transaction nobody kept goes on being served to the requests that follow.
	 *
	 * There is no question here of whether the write reached the storage, unlike the pattern above:
	 * every refusal of this command is settled by the guard before the boundary opens, so a rollback
	 * always undoes a write that had begun.
	 *
	 * A rollback of somebody else is not covered. A command running inside a transaction of an outer
	 * scenario is never told that one was rolled back - the platform publishes no event of a
	 * transaction - and the answers built under it stay as they are.
	 */
	private function undo(Connection $connection, EntityType $entityType): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (TransactionException)
		{
		}

		$this->descriptionService->reset($entityType);
	}
}
