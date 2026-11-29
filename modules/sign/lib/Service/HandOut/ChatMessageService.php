<?php

namespace Bitrix\Sign\Service\HandOut;

use Bitrix\Main;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sign\Item\HandOut\HandOut;
use Bitrix\Sign\Item\HandOut\HandOutItem;
use Bitrix\Sign\Item\Integration\Im\HandOut\Card;
use Bitrix\Sign\Item\Integration\Im\HandOut\CardIllustration;
use Bitrix\Sign\Item\Integration\Im\HandOut\CardKind;
use Bitrix\Sign\Operation\HandOut\GetIssuedFileUrl;
use Bitrix\Sign\Repository\HandOut\HandOutRepository;
use Bitrix\Sign\Service\Integration\Im\ImService;
use Bitrix\Sign\Service\Integration\Im\MessageTextSanitizer;
use Bitrix\Sign\Service\Integration\Imbot\HrBot;
use Bitrix\Sign\Service\Sign\UrlGeneratorService;
use Bitrix\Sign\Service\UserService;
use Bitrix\Sign\Type\HandOut\DeliveryMethod;
use Bitrix\Sign\Type\HandOut\ArchiveStatus;
use Bitrix\Sign\Type\HandOut\HandOutItemStatus;
use Bitrix\Sign\Type\HandOut\IssuedFileSubject;
use Bitrix\Sign\Type\User\Gender;

/**
 * The two chat cards of a hand-out: one to every recipient whose copies are ready, and one to the
 * initiator when the operation is over.
 *
 * The accompanying text is fixed and has no field the initiator could write into (BRIEF, Q-005). What
 * changes from one hand-out to another is only the data - the name of the kit, the documents in it and
 * the counters.
 *
 * Delivery is a best effort. A card that could not be sent is reported back as an unsuccessful result
 * and changes nothing else: the snapshot of the recipient stays, the operation is not cancelled and the
 * neighbouring recipients are not touched.
 */
class ChatMessageService
{
	/** Up to this many documents the card names all of them, above it - the first few and a count. */
	public const DOCUMENT_LIST_THRESHOLD = 5;

	/** How many documents are named when the kit does not fit into the threshold (AC-071). */
	public const DOCUMENTS_SHOWN_OVER_THRESHOLD = 3;

	/**
	 * The illustrations are files of the module and reach the card by their address: the attachment of
	 * the messenger carries a picture and not a style of its own, so an illustration drawn in CSS - the
	 * way the cards of the signing flow do it - is out of reach here.
	 */
	private const ILLUSTRATION_RECIPIENT = '/bitrix/js/sign/images/hand-out-issued.svg';
	private const ILLUSTRATION_INITIATOR = '/bitrix/js/sign/images/hand-out-result.svg';

	/**
	 * The size both illustrations are drawn in. A picture handed over without it is stretched to the
	 * width of the attachment and takes half the card; the clients only scale a picture down, so the
	 * card shows the illustration exactly as it was drawn.
	 */
	private const ILLUSTRATION_WIDTH = 167;
	private const ILLUSTRATION_HEIGHT = 154;

	private const LINE_BREAK = '[BR]';
	private const PARAGRAPH_BREAK = '[BR][BR]';

	/**
	 * What a card takes from the operation and not from the recipient it is addressed to: the documents
	 * of the kit and the name of the kit. The queue sends one card per recipient and both are the same
	 * in every one of them, so they are read once per operation. The pass of the queue carries at most
	 * its own budget of operations, so the memory of this is bounded by the pass.
	 *
	 * @var array<int, array{titles: list<string>, kitName: string, documents: list<\Bitrix\Sign\Item\Document>}>
	 */
	private array $kitByHandOutId = [];

	/**
	 * The gender of the author of an operation, kept apart from the kit: the card of the initiator is
	 * not written about them and must not pay for reading their profile.
	 *
	 * @var array<int, Gender>
	 */
	private array $genderByUserId = [];

	public function __construct(
		private readonly ImService $imService,
		private readonly HandOutRepository $handOutRepository,
		private readonly ServiceDocumentService $serviceDocumentService,
		private readonly HandOutTemplateService $templateService,
		private readonly UserService $userService,
		private readonly UrlGeneratorService $urlGenerator,
		private readonly MessageTextSanitizer $sanitizer,
		private readonly HrBot $hrBot,
	)
	{
	}

	/**
	 * The card of one recipient, sent once their whole kit is built. Whether the chat was chosen as the
	 * way of delivery at all is decided by the caller: this service is asked for a card, not for the
	 * scenario of the operation.
	 */
	public function sendToRecipient(HandOut $handOut, HandOutItem $item): Main\Result
	{
		$result = new Main\Result();
		if ($item->handOutId !== $handOut->getId() || $item->id === null)
		{
			return $result->addError(new Main\Error('Hand-out position belongs to another operation'));
		}

		if (
			$item->status !== HandOutItemStatus::Issued
			&& !($item->status === HandOutItemStatus::Failed && $item->hasSuccessfulDocumentResult())
		)
		{
			return $result->addError(new Main\Error('Nothing was handed out to this position'));
		}

		$urlResult = (new GetIssuedFileUrl(IssuedFileSubject::Item, $item->getId(), $item->userId))->launch();
		if (!$urlResult->isSuccess())
		{
			return $result->addErrors($urlResult->getErrors());
		}

		$downloadUrl = (string)($urlResult->getData()['url'] ?? '');
		if ($downloadUrl === '')
		{
			return $result->addError(new Main\Error('Hand-out card has no link to the archive'));
		}

		$kit = $this->getKit($handOut);
		$titles = $this->getRecipientTitles($kit, $item);

		$lang = $this->userService->getUserLanguage($item->userId);
		$title = (string)Loc::getMessage('SIGN_HAND_OUT_CHAT_RECIPIENT_TITLE', null, $lang);
		$body = $this->buildRecipientBody($handOut, $kit['kitName'], count($titles), $lang);
		$documents = $this->buildDocumentList($titles, $lang);

		$bodyLines = $documents === '' ? [$body] : [$body, $documents];
		if ($item->status === HandOutItemStatus::Failed)
		{
			$failedCount = $this->countFailedDocuments($item);
			$bodyLines[] = (string)Loc::getMessagePlural(
				'SIGN_HAND_OUT_CHAT_RECIPIENT_PARTIAL',
				$failedCount,
				['#FAILED_COUNT#' => $failedCount],
				$lang,
			);
		}

		return $this->imService->sendHandOutCard(new Card(
			kind: CardKind::Recipient,
			fromUserId: $this->resolveSenderId($handOut),
			toUserId: $item->userId,
			title: $title,
			text: $this->buildText(
				$title,
				$bodyLines,
				$downloadUrl,
				(string)Loc::getMessage('SIGN_HAND_OUT_CHAT_RECIPIENT_LINK', null, $lang),
			),
			illustration: $this->buildIllustration(self::ILLUSTRATION_RECIPIENT),
		));
	}

	/**
	 * One card per operation and not per recipient (AC-066): the initiator asked for a hand-out to a
	 * group and is told how the whole of it went.
	 */
	public function sendToInitiator(HandOut $handOut): Main\Result
	{
		$result = new Main\Result();
		if ($handOut->id === null || $handOut->createdById < 1)
		{
			return $result->addError(new Main\Error('Hand-out operation has no author'));
		}

		$lang = $this->userService->getUserLanguage($handOut->createdById);
		$kitName = $this->getKit($handOut)['kitName'];
		$title = (string)Loc::getMessage('SIGN_HAND_OUT_CHAT_INITIATOR_TITLE', null, $lang);
		$body = $this->buildInitiatorBody($handOut, $kitName, $lang);
		[$body, $actionUrl, $actionText] = $this->prepareInitiatorAction($handOut, $body, $kitName, $lang);

		return $this->imService->sendHandOutCard(new Card(
			kind: CardKind::Initiator,
			fromUserId: $this->resolveSenderId($handOut),
			toUserId: $handOut->createdById,
			title: $title,
			text: $this->buildText(
				$title,
				[$body],
				$actionUrl,
				$actionText,
			),
			illustration: $this->buildIllustration(self::ILLUSTRATION_INITIATOR),
		));
	}

	/**
	 * @return array{0: string, 1: string, 2: string}
	 */
	private function prepareInitiatorAction(
		HandOut $handOut,
		string $body,
		string $kitName,
		?string $lang,
	): array
	{
		if (!in_array(DeliveryMethod::Archive, $handOut->deliveryMethods, true))
		{
			return [
				$body,
				$this->urlGenerator->makeSignersListsUrl(),
				(string)Loc::getMessage('SIGN_HAND_OUT_CHAT_INITIATOR_LINK', null, $lang),
			];
		}

		if ($handOut->recipientCount > 1)
		{
			return [
				$body,
				$this->urlGenerator->makeHandOutResultUrl($handOut->getId()),
				(string)Loc::getMessage('SIGN_HAND_OUT_CHAT_INITIATOR_LINK', null, $lang),
			];
		}

		if ($handOut->archiveStatus !== ArchiveStatus::Ready)
		{
			return [$body, '', ''];
		}

		/** @var HandOutItem|null $item */
		$item = $this->handOutRepository->listItemsPageByNumber($handOut->getId(), 1, 1)->getFirst();
		$user = $item === null ? null : $this->userService->getUserById($item->userId);
		if ($user !== null)
		{
			$body = (string)Loc::getMessage(
				'SIGN_HAND_OUT_CHAT_INITIATOR_SINGLE_BODY',
				[
					'#KIT_NAME#' => $this->sanitizer->toSafeBBCode($kitName),
					'#EMPLOYEE_NAME#' => $this->sanitizer->toSafeBBCode($this->userService->getUserName($user)),
				],
				$lang,
			);
		}

		$urlResult = (new GetIssuedFileUrl(
			IssuedFileSubject::Operation,
			$handOut->getId(),
			$handOut->createdById,
		))->launch();
		if (!$urlResult->isSuccess())
		{
			return [$body, '', ''];
		}

		$downloadUrl = (string)($urlResult->getData()['url'] ?? '');

		return [
			$body,
			$downloadUrl,
			(string)Loc::getMessage('SIGN_HAND_OUT_CHAT_INITIATOR_DOWNLOAD', null, $lang),
		];
	}

	private function buildIllustration(string $url): CardIllustration
	{
		return new CardIllustration($url, self::ILLUSTRATION_WIDTH, self::ILLUSTRATION_HEIGHT);
	}

	/**
	 * The card comes from the bot of the HR scenario and not from the initiator in person (AC-038); on a
	 * portal where the bot is not registered the initiator stands for it, as everywhere else in the
	 * module.
	 */
	private function resolveSenderId(HandOut $handOut): int
	{
		return $this->hrBot->getBotUserId() ?? $handOut->createdById;
	}

	private function buildRecipientBody(HandOut $handOut, string $kitName, int $documentCount, ?string $lang): string
	{
		$messageId = match ($this->getAuthorGender($handOut->createdById))
		{
			Gender::MALE => 'SIGN_HAND_OUT_CHAT_RECIPIENT_BODYM',
			Gender::FEMALE => 'SIGN_HAND_OUT_CHAT_RECIPIENT_BODYF',
			default => 'SIGN_HAND_OUT_CHAT_RECIPIENT_BODY',
		};

		return (string)Loc::getMessage(
			$messageId,
			[
				'#INITIATOR_NAME#' => $this->buildAuthorMention($handOut->createdById),
				'#KIT_NAME#' => $this->sanitizer->toSafeBBCode($kitName),
				'#DOCUMENT_COUNT#' => Loc::getMessagePlural(
					'SIGN_HAND_OUT_CHAT_DOCUMENT_COUNT',
					$documentCount,
					['#COUNT#' => $documentCount],
					$lang,
				),
			],
			$lang,
		);
	}

	private function buildInitiatorBody(HandOut $handOut, string $kitName, ?string $lang): string
	{
		[$deliveredCount, $undeliveredCount, $failedCount] = $this->countOutcomes($handOut);

		$body = (string)Loc::getMessage(
			'SIGN_HAND_OUT_CHAT_INITIATOR_BODY',
			[
				'#KIT_NAME#' => $this->sanitizer->toSafeBBCode($kitName),
				'#RECIPIENT_COUNT#' => $this->countRecipients($deliveredCount, $lang),
			],
			$lang,
		);

		if ($undeliveredCount > 0)
		{
			$body .= '. ' . Loc::getMessage(
				'SIGN_HAND_OUT_CHAT_INITIATOR_UNDELIVERED',
				['#UNDELIVERED_COUNT#' => $this->countRecipients($undeliveredCount, $lang)],
				$lang,
			);
		}

		if ($failedCount < 1)
		{
			return $body;
		}

		return $body . '. ' . Loc::getMessage(
			'SIGN_HAND_OUT_CHAT_INITIATOR_FAILED',
			['#FAILED_COUNT#' => $this->countRecipients($failedCount, $lang)],
			$lang,
		);
	}

	/**
	 * Every one of the three numbers of the summary counts the same thing - employees - and none of the
	 * three sentences around it names them, so the number carries its noun and the agreement of the
	 * plural with it. A bare number ends the sentence on a digit in every locale of the module.
	 */
	private function countRecipients(int $count, ?string $lang): string
	{
		return (string)Loc::getMessagePlural(
			'SIGN_HAND_OUT_CHAT_INITIATOR_RECIPIENT_COUNT',
			$count,
			['#COUNT#' => $count],
			$lang,
		);
	}

	/**
	 * Counted by the database and not over the composition: the card is one on the whole operation, and
	 * a hand-out to a department would bring its every position into memory for the sake of three numbers.
	 *
	 * Handed out and delivered are two different answers to the initiator, so the card gives them apart.
	 * A snapshot that was built while the card carrying it never reached the employee is not a hand-out
	 * the initiator can act on: the summary would otherwise report as received exactly the documents
	 * nobody has seen.
	 *
	 * @return array{0: int, 1: int, 2: int} recipients who got their kit, recipients who hold it without
	 *         having been told, and recipients who did not get it at all
	 */
	private function countOutcomes(HandOut $handOut): array
	{
		$counts = $this->handOutRepository->countItemsByStatus($handOut->getId());
		$issued = $counts[HandOutItemStatus::Issued->value] ?? 0;
		// a recipient skipped over incomplete data and a copy that failed to build are one thing for the
		// initiator: the employee has not got their documents. A position still waiting is neither: the
		// card is sent when nothing waits any more.
		$failed = ($counts[HandOutItemStatus::Skipped->value] ?? 0) + ($counts[HandOutItemStatus::Failed->value] ?? 0);

		// an operation that sends no cards owes none, so everything issued in it has been handed out
		if (!in_array(DeliveryMethod::Chat, $handOut->deliveryMethods, true))
		{
			return [$issued, 0, $failed];
		}

		$undelivered = $this->handOutRepository->countUndeliveredItems($handOut->getId());
		$partialUndelivered = $this->handOutRepository->countUndeliveredPartialItems($handOut->getId());
		$issuedUndelivered = max($undelivered - $partialUndelivered, 0);

		return [max($issued - $issuedUndelivered, 0), $undelivered, $failed];
	}

	/**
	 * The kit of the operation, read once: a hand-out to a department sends a card per employee, and
	 * the documents of the kit and its name are the same in all of them.
	 *
	 * @return array{titles: list<string>, kitName: string, documents: list<\Bitrix\Sign\Item\Document>}
	 */
	private function getKit(HandOut $handOut): array
	{
		$handOutId = $handOut->getId();
		if (isset($this->kitByHandOutId[$handOutId]))
		{
			return $this->kitByHandOutId[$handOutId];
		}

		$documents = $this->serviceDocumentService->listKitComposition($handOut);
		$titles = $this->listKitDocumentTitles($documents);
		$kit = [
			'titles' => $titles,
			'kitName' => $this->resolveKitName($handOut, $titles),
			'documents' => $documents,
		];

		// an operation without an identifier is not one the queue serves, and two of them would share
		// one key here
		if ($handOutId > 0)
		{
			$this->kitByHandOutId[$handOutId] = $kit;
		}

		return $kit;
	}

	/**
	 * @param array{titles: list<string>, kitName: string, documents: list<\Bitrix\Sign\Item\Document>} $kit
	 *
	 * @return list<string>
	 */
	private function getRecipientTitles(array $kit, HandOutItem $item): array
	{
		if ($item->status !== HandOutItemStatus::Failed)
		{
			return $kit['titles'];
		}

		$titles = [];
		foreach ($kit['documents'] as $document)
		{
			$sourceDocumentId = (int)$document->createdFromDocumentId;
			$title = trim((string)$document->title);
			if ($sourceDocumentId > 0 && $title !== '' && $item->isDocumentResultSuccessful($sourceDocumentId))
			{
				$titles[] = $title;
			}
		}

		return $titles;
	}

	private function countFailedDocuments(HandOutItem $item): int
	{
		$count = 0;
		foreach ($item->documentResults as $documentResult)
		{
			if (($documentResult['state'] ?? null) === HandOutItem::DOCUMENT_RESULT_STATE_ERROR)
			{
				$count++;
			}
		}

		return $count;
	}

	/**
	 * The name of the author opens their profile, so the card names them the way any message of the
	 * portal does: the short mention tag, which the messenger fills with the current name of the user
	 * itself (`\Bitrix\Im\Text::modifyShortUserTag`). Nothing written by a person goes into the tag, so
	 * there is nothing here to escape - and the name stays right after the author renames themselves.
	 */
	private function buildAuthorMention(int $userId): string
	{
		return '[USER=' . $userId . '][/USER]';
	}

	private function getAuthorGender(int $userId): Gender
	{
		return $this->genderByUserId[$userId] ??= $this->userService->getGender($userId);
	}

	/**
	 * Q-4: the kit is named after the folder its templates lie in, and a kit assembled outside a folder
	 * borrows the name of its first document - the same rule the archive of the recipient follows.
	 *
	 * @param list<string> $titles
	 */
	private function resolveKitName(HandOut $handOut, array $titles): string
	{
		return $this->templateService->resolveFolderTitle($handOut) ?? ($titles[0] ?? '');
	}

	/**
	 * The names of the documents of the kit, in the order its templates were chosen.
	 *
	 * Read off what the operation has handed out and not off the documents of its templates: a card
	 * that could not be sent is repeated by the queue, and a template deleted in between took every
	 * name of the kit with it - the card came back naming no documents and with an empty kit name,
	 * while the copies it is about were still with their recipient. The service document carries the
	 * title of the template document it was made from, so the names are the same ones either way.
	 *
	 * @return list<string>
	 */
	private function listKitDocumentTitles(array $documents): array
	{
		$titles = [];
		foreach ($documents as $document)
		{
			$title = trim((string)$document->title);
			if ($title !== '')
			{
				$titles[] = $title;
			}
		}

		return $titles;
	}

	/**
	 * The list of documents by the threshold (AC-071): a kit of five documents and fewer is named in
	 * full, a longer one gives its first three and the number of the rest.
	 *
	 * @param list<string> $titles
	 */
	private function buildDocumentList(array $titles, ?string $lang): string
	{
		if ($titles === [])
		{
			return '';
		}

		$shown = count($titles) <= self::DOCUMENT_LIST_THRESHOLD
			? $titles
			: array_slice($titles, 0, self::DOCUMENTS_SHOWN_OVER_THRESHOLD);

		$lines = array_map(fn(string $title): string => $this->sanitizer->toSafeBBCode($title), $shown);

		$rest = count($titles) - count($shown);
		if ($rest > 0)
		{
			$lines[] = (string)Loc::getMessagePlural(
				'SIGN_HAND_OUT_CHAT_RECIPIENT_REST',
				$rest,
				['#COUNT#' => $rest],
				$lang,
			);
		}

		return implode(self::LINE_BREAK, $lines);
	}

	/**
	 * The whole card, and it always ends with the link: the attachment carries the illustration alone,
	 * and it is shown neither in a push, nor in the preview of the chat list, nor in a client that does
	 * not know its blocks - the way to the file must survive all of them.
	 *
	 * @param list<string> $bodyLines
	 */
	private function buildText(string $title, array $bodyLines, string $url = '', string $linkText = ''): string
	{
		$parts = array_merge(['[B]' . $title . '[/B]'], $bodyLines);
		if ($url !== '' && $linkText !== '')
		{
			$parts[] = '[URL=' . $url . ']' . $linkText . '[/URL]';
		}

		return implode(self::PARAGRAPH_BREAK, $parts);
	}
}
