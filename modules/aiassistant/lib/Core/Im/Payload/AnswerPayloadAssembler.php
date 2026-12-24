<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Im\Payload;

use Bitrix\AiAssistant\Core\Dto\AnswerPayloadDto;
use Bitrix\AiAssistant\Core\Dto\OutboundFileDeliveryReportDto;
use Bitrix\AiAssistant\Core\Enum\OutboundFileFallbackReason;
use Bitrix\AiAssistant\Core\Im\BuiltBlockFilesAvailability;
use Bitrix\AiAssistant\Core\Im\GalleryBlockAvailability;
use Bitrix\AiAssistant\Core\Im\ServiceBlockAvailability;
use Bitrix\AiAssistant\Core\Message\SourceData;
use Bitrix\AiAssistant\Core\Service\Command\SendContextualStatus;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Message\BlocksBuilder\BuilderError;
use Bitrix\Im\V2\Message\BlocksBuilder\BuilderResult;
use Bitrix\Im\V2\Message\BlocksBuilder\Entity\BlockType;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\BlockItem;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Builder;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Entity\Color;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Entity\SpaceDividerSize;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Field\Fold;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Field\List\UnorderedListElements;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Field\Sources;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

/**
 * Assembles the payload of a final answer: thinking fold, divider, answer text with its sources, files
 * of the answer, gallery, notice about what did not make it - in that order and never in another.
 *
 * The only decisions the assembler makes on its own are the ones about a block it cannot deliver.
 * Everything else - whether a picture is fit for the gallery, what an unsuccessful result means,
 * which message parameters the answer carries - belongs to the caller.
 */
final class AnswerPayloadAssembler
{
	public const GALLERY_BLOCK_ID = 'aiassistant-answer-gallery';
	public const GALLERY_NOTICE_BLOCK_ID = 'aiassistant-gallery-notice';
	public const FILE_BLOCK_ID = 'aiassistant-answer-files';

	/**
	 * Reasons the reader is told about, in the order their lines appear in the notice. A reason missing
	 * here is silent by design: BlockUnavailable takes nothing away from the reader - a portal without
	 * the file block shows what it can and sends the rest with the tail message - so an answer whose
	 * only reason is that one carries no notice at all.
	 */
	private const NOTICE_LABEL_KEYS = [
		OutboundFileFallbackReason::BlockLimit->value => 'AIASSISTANT_ANSWER_FILES_SHOWN_SEPARATELY',
		OutboundFileFallbackReason::BuildRejected->value => 'AIASSISTANT_ANSWER_FILES_SHOWN_SEPARATELY',
		OutboundFileFallbackReason::FolderRejected->value => 'AIASSISTANT_ANSWER_FILES_NOT_ATTACHED',
		OutboundFileFallbackReason::FileMissing->value => 'AIASSISTANT_ANSWER_FILES_NOT_ATTACHED',
	];

	private const IMAGES_UNDELIVERED_PHRASE_KEY = 'AIASSISTANT_ANSWER_PAYLOAD_IMAGES_UNDELIVERED';

	/**
	 * @param OutboundFileDeliveryReportDto|null $report out: what the assembled payload really shows,
	 *     the rebuilt answer when the assembly had to degrade. Null means nothing was assembled or the
	 *     assembly failed, and the files of the answer are none of the payload's business.
	 * @param bool|null $surveyBlockPublished out: whether the payload that came out of the ladder still
	 *     carries the form of the survey. Null means no payload came out at all, and false means the
	 *     ladder gave the form up - either way nothing asks the user anything, and the question must
	 *     not be counted as shown.
	 * @return BuilderResult|null null only when there is nothing to assemble and the caller allows it;
	 *     an unsuccessful result is handed out as it is, the caller decides what to do with it
	 */
	public function build(
		AnswerPayloadDto $answer,
		Chat $chat,
		?OutboundFileDeliveryReportDto &$report = null,
		?bool &$surveyBlockPublished = null,
	): ?BuilderResult
	{
		// Before any of the returns below: a caller reusing the variables would otherwise read the
		// report of the previous answer as the report of this one.
		$report = null;
		$surveyBlockPublished = null;

		$sourcesField = $this->buildSourcesField($answer->sources);
		$notice = $this->buildNoticeText($answer);

		// A turn none of whose files made it has the notice as the only thing left to say: a file the
		// folder check rejected reaches no file tail either, so without the assembly it would disappear
		// in silence. The survey counts the same way: it is the reason the payload exists at all for an
		// answer that has nothing else to show.
		if (
			$sourcesField === null
			&& $answer->galleryFileIds === []
			&& $answer->fileBlockFileIds === []
			&& $answer->undeliveredImageCount === 0
			&& $notice === null
			&& $answer->surveyBlock === null
			&& !$answer->forceBlock
		)
		{
			return null;
		}

		// An im without the gallery block would fail on the call itself, so the pictures are handed
		// over to the same degradation the rejected gallery goes through. In a whole flow this branch
		// stays unreachable: the classification that fills galleryFileIds asks the same capability.
		if ($answer->galleryFileIds !== [] && !GalleryBlockAvailability::isAvailable())
		{
			return $this->buildWithoutGallery($answer, $chat, $report, $surveyBlockPublished);
		}

		$result = $this->assembleBlocks($answer, $sourcesField, $notice, $chat);

		// The form of the survey is the first thing the ladder gives up: an im that refuses it takes
		// the whole message down with it, and the answer the reader came for is worth more than the
		// question about it.
		if (!$result->isSuccess() && $answer->surveyBlock !== null)
		{
			$this->logRejectedSurveyBlock($chat, $result);

			return $this->buildWithoutSurveyBlock($answer, $chat, $report, $surveyBlockPublished);
		}

		if ($this->isFileBlockSetIncomplete($result, $answer->fileBlockFileIds))
		{
			$this->logRejectedBlock(BlockType::File, $answer->fileBlockFileIds, $chat, $result);

			return $this->buildWithoutFileBlock($answer, $chat, $report, $surveyBlockPublished);
		}

		if ($this->isGalleryBlockSetIncomplete($result, $answer->galleryFileIds))
		{
			$this->logRejectedBlock(BlockType::Gallery, $answer->galleryFileIds, $chat, $result);

			return $this->buildWithGallerySurvivors($answer, $result, $chat, $report, $surveyBlockPublished);
		}

		// The sets are the ones the verification above just found whole, so this is what the payload
		// really shows.
		if ($result->isSuccess())
		{
			$report = new OutboundFileDeliveryReportDto(
				deliveredInBlockFileIds: $answer->fileBlockFileIds,
				deliveredInGalleryFileIds: $answer->galleryFileIds,
				fallbackReasons: $answer->fallbackReasons,
			);
			$surveyBlockPublished = $answer->surveyBlock !== null;
		}

		return $result;
	}

	/**
	 * The blocks of one answer in the order they are published, without the ladder of degradations:
	 * the ladder belongs to build(), which is the only place that decides what an unusable block costs.
	 */
	private function assembleBlocks(
		AnswerPayloadDto $answer,
		?Sources $sourcesField,
		?string $notice,
		Chat $chat,
	): BuilderResult
	{
		$builder = new Builder($chat);

		if ($answer->thinkingSteps !== [])
		{
			$elements = UnorderedListElements::create();
			foreach ($answer->thinkingSteps as $step)
			{
				$elements->addElement($step);
			}

			// An empty caption is rejected by im and would take the whole payload down: the block goes
			// without the fold instead.
			$duration = (string)$answer->thinkingDuration;

			if (ServiceBlockAvailability::isAvailable())
			{
				$builder->addBlock(
					BlockItem::createUnorderedListBlock(
						$elements,
						Color::Tertiary,
						null,
						$duration === '' ? null : Fold::create($duration),
						null,
						SendContextualStatus::THINKING_FOLD_BLOCK_ID,
					)->asService(),
				);
			}
			else
			{
				$builder->addUnorderedListBlock(
					$elements,
					Color::Tertiary,
					null,
					$duration === '' ? null : Fold::create($duration),
					null,
					SendContextualStatus::THINKING_FOLD_BLOCK_ID,
				);
			}
			$builder->addSpaceDividerBlock(SpaceDividerSize::Medium);
		}

		$builder->addTextBlock($answer->text, $sourcesField);

		// The files of the answer stand after the text the reader came for, parted from it by a divider,
		// and the block is a service one: a regular file block writes the file names into the text of
		// the payload, and that text is what the chat list preview and the search read.
		if ($answer->fileBlockFileIds !== [])
		{
			$builder->addSpaceDividerBlock(SpaceDividerSize::Small);
			$builder->addBlock(
				BlockItem::createFileBlock($answer->fileBlockFileIds, self::FILE_BLOCK_ID)->asService(),
			);
		}

		if ($answer->galleryFileIds !== [])
		{
			$builder->addGalleryBlock($answer->galleryFileIds, self::GALLERY_BLOCK_ID);
		}

		// One notice block for the whole answer, one line per reason: a second one would break the rule
		// of a single notice per message. The id of the block is the one the gallery notice was
		// published with and stays as it is - changing it would change a payload already in the chats.
		if ($notice !== null)
		{
			$builder->addTextBlock($notice, null, self::GALLERY_NOTICE_BLOCK_ID);
		}

		// The survey is asked after everything the answer had to say, the notice included: it is not
		// a part of the answer and must never stand between the reader and it.
		if ($answer->surveyBlock !== null)
		{
			$builder->addBlock($answer->surveyBlock);
		}

		return $builder->build();
	}

	/**
	 * Whether this answer has anything to tell the reader about the files it could not show. A set the
	 * folder check rejected reaches neither the answer nor the tail, so the notice alone is reason
	 * enough for a delivery path to assemble a payload.
	 *
	 * Counts the lines without resolving their phrases: the caller asks this and then calls build(),
	 * and a phrase that resolves empty must leave one record in the log, not the same one twice.
	 */
	public function hasNotice(AnswerPayloadDto $answer): bool
	{
		return $this->collectNoticeCounts($answer) !== [];
	}

	/**
	 * The set of the file block, checked without naming a single symbol of the file block release of im
	 * to an older portal. The early exit below is load-bearing and not a repetition of the one inside
	 * isBlockSetIncomplete(): BlockType::File and BuilderError::FILE_* arrived together with the
	 * capability FileBlockAvailability asks about, and on a portal without it the set is always empty.
	 *
	 * @param int[] $fileIds
	 */
	private function isFileBlockSetIncomplete(BuilderResult $result, array $fileIds): bool
	{
		if ($fileIds === [])
		{
			return false;
		}

		return $this->isBlockSetIncomplete(
			$result,
			$fileIds,
			BlockType::File,
			[BuilderError::FILE_FILES_NOT_AVAILABLE, BuilderError::FILE_AUDIO_BLOCK_NOT_AVAILABLE],
		);
	}

	/**
	 * The same guard one release earlier: the gallery block brought BuilderError::GALLERY_FILES_NOT_AVAILABLE
	 * with it and the case of the block type just before it, so an im older than the gallery must not
	 * reach the call below either. On such a portal the set is always empty - build() hands the pictures
	 * to buildWithoutGallery() before it gets here.
	 *
	 * @param int[] $fileIds
	 */
	private function isGalleryBlockSetIncomplete(BuilderResult $result, array $fileIds): bool
	{
		if ($fileIds === [])
		{
			return false;
		}

		return $this->isBlockSetIncomplete(
			$result,
			$fileIds,
			BlockType::Gallery,
			[BuilderError::GALLERY_FILES_NOT_AVAILABLE],
		);
	}

	/**
	 * A build counts as done only when the block it produced holds every file that was asked for. im
	 * applies its own limit and its own validation and drops what does not pass without an error - it
	 * answers with one only when nothing at all is left of the block - so a partial block would take
	 * files away from the answer without a word.
	 *
	 * Ids repeated in the set are compared once: im keeps one entry per file, and that collapse is a
	 * known property of the set, not a loss.
	 *
	 * A build that failed for a reason of its own - a payload too long, a field of another block - is
	 * not an answer about this block: it is handed out as it is, and the reader gets the plain text of
	 * the answer instead of a rebuilt payload that would fail the same way.
	 *
	 * @param int[] $fileIds
	 * @param string[] $rejectionCodes the errors of im that speak about this block itself: the portal
	 *     has no such block, or not one file of the set passed its validation
	 */
	private function isBlockSetIncomplete(
		BuilderResult $result,
		array $fileIds,
		BlockType $blockType,
		array $rejectionCodes,
	): bool
	{
		if ($fileIds === [])
		{
			return false;
		}

		if (!$result->isSuccess())
		{
			return $this->isBlockRejected($result, $rejectionCodes);
		}

		$builtFileIds = $this->builtFilesOfType($result, $blockType);
		if ($builtFileIds === null)
		{
			// An im that cannot be asked what its block kept publishes the answer as it was assembled -
			// which is how the gallery was published before this verification existed.
			return false;
		}

		return array_diff(array_unique($fileIds), $builtFileIds) !== [];
	}

	/**
	 * @param string[] $rejectionCodes
	 */
	private function isBlockRejected(BuilderResult $result, array $rejectionCodes): bool
	{
		foreach ($result->getErrors() as $error)
		{
			if (in_array((string)$error->getCode(), $rejectionCodes, true))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The files a built block really holds. Null means this im cannot be asked at all: reading them
	 * back arrived one release later than the gallery block, and there are portals with a working
	 * gallery and no such reader.
	 *
	 * @return int[]|null
	 */
	private function builtFilesOfType(BuilderResult $result, BlockType $blockType): ?array
	{
		if (!BuiltBlockFilesAvailability::isAvailable())
		{
			return null;
		}

		return $result->getBlocksBuilder()?->getFilesOfType($blockType) ?? [];
	}

	/**
	 * A file block im refused takes the whole message down with it, so the answer is assembled once more
	 * without that block. The set is not narrowed to the files that passed, the way an incomplete gallery
	 * is, and it is not written off either: a gallery is a way of showing pictures inside the answer,
	 * while the file block is a way of delivering files, so the whole set is handed over to the tail
	 * message under the BuildRejected reason - and the notice of the rebuilt answer says exactly that.
	 * Showing half of a set of files would leave the reader with no way of telling which half.
	 *
	 * The second assembly carries no file block, so it never reaches this branch again.
	 */
	private function buildWithoutFileBlock(
		AnswerPayloadDto $answer,
		Chat $chat,
		?OutboundFileDeliveryReportDto &$report,
		?bool &$surveyBlockPublished,
	): ?BuilderResult
	{
		$reason = OutboundFileFallbackReason::BuildRejected->value;
		$fallbackReasons = $answer->fallbackReasons;
		$fallbackReasons[$reason] = ($fallbackReasons[$reason] ?? 0) + count($answer->fileBlockFileIds);

		$degraded = new AnswerPayloadDto(
			text: $answer->text,
			sources: $answer->sources,
			galleryFileIds: $answer->galleryFileIds,
			undeliveredImageCount: $answer->undeliveredImageCount,
			thinkingSteps: $answer->thinkingSteps,
			thinkingDuration: $answer->thinkingDuration,
			// An answer that had nothing but files would otherwise degrade into null, and the notice
			// about them would be lost together with the answer.
			forceBlock: true,
			fileBlockFileIds: [],
			fallbackReasons: $fallbackReasons,
			surveyBlock: $answer->surveyBlock,
		);

		return $this->build($degraded, $chat, $report, $surveyBlockPublished);
	}

	/**
	 * im keeps the pictures that passed its validation and drops the rest without a word, so a gallery
	 * that came back short is assembled once more with the ones that passed: the reader sees what can be
	 * shown, and only the dropped ones are counted as undelivered.
	 *
	 * The narrowing happens once: a second round would shrink the set again and again, so anything
	 * wrong with the narrowed assembly costs the gallery whole.
	 *
	 * @param BuilderResult $rejected the assembly whose gallery came back short of its set
	 */
	private function buildWithGallerySurvivors(
		AnswerPayloadDto $answer,
		BuilderResult $rejected,
		Chat $chat,
		?OutboundFileDeliveryReportDto &$report,
		?bool &$surveyBlockPublished,
	): ?BuilderResult
	{
		// Repeated ids are collapsed on both sides: im keeps one entry per file, so a picture named
		// twice is one picture of the gallery and not a loss.
		$plannedFileIds = array_values(array_unique($answer->galleryFileIds));
		$builtFileIds = $this->builtFilesOfType($rejected, BlockType::Gallery) ?? [];
		$survivors = array_values(array_intersect($plannedFileIds, $builtFileIds));

		if ($survivors === [])
		{
			return $this->buildWithoutGallery($answer, $chat, $report, $surveyBlockPublished);
		}

		$narrowed = new AnswerPayloadDto(
			text: $answer->text,
			sources: $answer->sources,
			galleryFileIds: $survivors,
			undeliveredImageCount: $answer->undeliveredImageCount + count($plannedFileIds) - count($survivors),
			thinkingSteps: $answer->thinkingSteps,
			thinkingDuration: $answer->thinkingDuration,
			forceBlock: $answer->forceBlock,
			fileBlockFileIds: $answer->fileBlockFileIds,
			fallbackReasons: $answer->fallbackReasons,
			surveyBlock: $answer->surveyBlock,
		);

		$result = $this->assembleBlocks(
			$narrowed,
			$this->buildSourcesField($narrowed->sources),
			$this->buildNoticeText($narrowed),
			$chat,
		);

		if (
			!$result->isSuccess()
			|| $this->isGalleryBlockSetIncomplete($result, $survivors)
			|| $this->isFileBlockSetIncomplete($result, $narrowed->fileBlockFileIds)
		)
		{
			return $this->buildWithoutGallery($answer, $chat, $report, $surveyBlockPublished);
		}

		$report = new OutboundFileDeliveryReportDto(
			deliveredInBlockFileIds: $narrowed->fileBlockFileIds,
			deliveredInGalleryFileIds: $survivors,
			fallbackReasons: $narrowed->fallbackReasons,
		);
		$surveyBlockPublished = $narrowed->surveyBlock !== null;

		return $result;
	}

	/**
	 * The same answer without the form of the survey. The form is never narrowed and never retried:
	 * a question the portal cannot render is simply not asked, the delivered record of it stays as
	 * it is and the next successful run offers a new one.
	 *
	 * The second assembly carries no survey block, so it never reaches this branch again.
	 */
	private function buildWithoutSurveyBlock(
		AnswerPayloadDto $answer,
		Chat $chat,
		?OutboundFileDeliveryReportDto &$report,
		?bool &$surveyBlockPublished,
	): ?BuilderResult
	{
		$degraded = new AnswerPayloadDto(
			text: $answer->text,
			sources: $answer->sources,
			galleryFileIds: $answer->galleryFileIds,
			undeliveredImageCount: $answer->undeliveredImageCount,
			thinkingSteps: $answer->thinkingSteps,
			thinkingDuration: $answer->thinkingDuration,
			forceBlock: $answer->forceBlock,
			fileBlockFileIds: $answer->fileBlockFileIds,
			fallbackReasons: $answer->fallbackReasons,
			surveyBlock: null,
		);

		return $this->build($degraded, $chat, $report, $surveyBlockPublished);
	}

	/**
	 * The last resort of the gallery: the block is dropped whole when this portal has no gallery at all,
	 * when not a single picture passed the validation of im and when the narrowed gallery failed too.
	 * Every picture of the turn is counted as undelivered then: the incoming counter was taken before
	 * the assembly, and a picture dropped from the gallery reaches no file tail either - without the
	 * recount it would disappear in silence.
	 *
	 * The second assembly carries no gallery, so it never reaches this branch again.
	 */
	private function buildWithoutGallery(
		AnswerPayloadDto $answer,
		Chat $chat,
		?OutboundFileDeliveryReportDto &$report,
		?bool &$surveyBlockPublished,
	): ?BuilderResult
	{
		$degraded = new AnswerPayloadDto(
			text: $answer->text,
			sources: $answer->sources,
			galleryFileIds: [],
			undeliveredImageCount: $answer->undeliveredImageCount + count($answer->galleryFileIds),
			thinkingSteps: $answer->thinkingSteps,
			thinkingDuration: $answer->thinkingDuration,
			// An answer that had nothing but pictures would otherwise degrade into null, and the notice
			// about them would be lost together with the answer.
			forceBlock: true,
			fileBlockFileIds: $answer->fileBlockFileIds,
			fallbackReasons: $answer->fallbackReasons,
			surveyBlock: $answer->surveyBlock,
		);

		return $this->build($degraded, $chat, $report, $surveyBlockPublished);
	}

	/**
	 * @param SourceData[] $sources
	 */
	private function buildSourcesField(array $sources): ?Sources
	{
		$field = null;
		foreach ($sources as $source)
		{
			if (!$source instanceof SourceData)
			{
				continue;
			}

			$id = (int)$source->id;
			if ($id <= 0)
			{
				continue;
			}

			$field ??= Sources::create();
			$field->addSource($id, $source->url, $source->title, $source->description);
		}

		return $field;
	}

	/**
	 * Everything the answer has to tell the reader about the files it could not show, as one text: a
	 * line per phrase, in the order of the blocks the lines speak about. null means there is nothing
	 * to tell.
	 *
	 * An empty phrase is rejected by im and would take the blocks down together with the notice, so a
	 * missing translation costs the line alone - and a line, because for FolderRejected the notice is
	 * the only thing the reader ever gets about that file.
	 */
	private function buildNoticeText(AnswerPayloadDto $answer): ?string
	{
		$lines = [];
		foreach ($this->collectNoticeCounts($answer) as $phraseKey => $count)
		{
			$line = $this->resolveNoticeLine($phraseKey, $count);
			if ($line === '')
			{
				$this->getTracedLogger()->error(sprintf(
					'AnswerPayloadAssembler: the phrase %s resolved empty, %d file(s) left unexplained',
					$phraseKey,
					$count,
				));

				continue;
			}

			$lines[] = $line;
		}

		return $lines === [] ? null : implode(PHP_EOL, $lines);
	}

	/**
	 * A line about the files of the answer names how many of them it speaks for, so its phrase is
	 * written in plural forms and resolved by the count. The line about the pictures belongs to another
	 * feature, which keeps it countless: asking for a plural form there would find no phrase at all,
	 * because getMessagePlural() falls back to the _PLURAL_1 key and never to the bare one.
	 */
	private function resolveNoticeLine(string $phraseKey, int $count): string
	{
		if ($phraseKey === self::IMAGES_UNDELIVERED_PHRASE_KEY)
		{
			return (string)Loc::getMessage($phraseKey);
		}

		return (string)Loc::getMessagePlural($phraseKey, $count, ['#COUNT#' => $count]);
	}

	/**
	 * How many files each line of the notice speaks for, in the order the lines appear: the reasons of
	 * the file block first, the pictures nobody will see last.
	 *
	 * @return array<string, int> phrase key => file count
	 */
	private function collectNoticeCounts(AnswerPayloadDto $answer): array
	{
		$countsByPhrase = [];
		foreach (self::NOTICE_LABEL_KEYS as $reason => $phraseKey)
		{
			$count = $answer->fallbackReasons[$reason] ?? 0;
			if ($count > 0)
			{
				$countsByPhrase[$phraseKey] = ($countsByPhrase[$phraseKey] ?? 0) + $count;
			}
		}

		if ($answer->undeliveredImageCount > 0)
		{
			$countsByPhrase[self::IMAGES_UNDELIVERED_PHRASE_KEY] = $answer->undeliveredImageCount;
		}

		return $countsByPhrase;
	}

	/**
	 * @param int[] $fileIds
	 */
	private function logRejectedBlock(BlockType $blockType, array $fileIds, Chat $chat, BuilderResult $result): void
	{
		$this->getTracedLogger()->warning(
			sprintf(
				'AnswerPayloadAssembler: %s block came back short of its set, reassembling the answer',
				$blockType->value,
			),
			[
				'chat_id' => $chat->getChatId(),
				'file_ids' => $fileIds,
				'errors' => array_map(
					static fn (Error $error): string => $error->getCode() . ':' . $error->getMessage(),
					$result->getErrors(),
				),
			],
		);
	}

	private function logRejectedSurveyBlock(Chat $chat, BuilderResult $result): void
	{
		$this->getTracedLogger()->warning(
			'AnswerPayloadAssembler: the survey block was refused, reassembling the answer without it',
			[
				'chat_id' => $chat->getChatId(),
				'errors' => array_map(
					static fn (Error $error): string => $error->getCode() . ':' . $error->getMessage(),
					$result->getErrors(),
				),
			],
		);
	}

	private function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}
}
