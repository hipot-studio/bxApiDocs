<?php declare (strict_types=1);

namespace Bitrix\AiAssistant\Core\Message;

use Bitrix\AiAssistant\Core\Dto\OutboundFileClassificationDto;
use Bitrix\AiAssistant\Core\Dto\OutboundFileDeliveryReportDto;
use Bitrix\AiAssistant\Core\Enum\ButtonAction;
use Bitrix\AiAssistant\Core\Enum\ButtonStyle;
use Bitrix\AiAssistant\Core\Enum\MessageType;
use Bitrix\AiAssistant\Core\Message\Parameter\Button;
use Bitrix\AiAssistant\Core\Message\Parameter\ButtonsParameter;
use Bitrix\AiAssistant\Core\Message\Parameter\Parameter;
use Bitrix\AiAssistant\Core\Message\Parameter\Parameters;
use Bitrix\AiAssistant\Core\Message\Parameter\DefaultParameter;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\BlockItem;

abstract class Message
{
	protected string $content;
	protected Parameters $params;
	private ButtonsParameter $buttons;

	/** @var SourceData[] */
	private array $sources = [];

	private ?OutboundFileClassificationDto $outboundFileClassification = null;

	private ?OutboundFileDeliveryReportDto $outboundFileDeliveryReport = null;

	private ?BlockItem $surveyBlock = null;

	private ?bool $surveyBlockPublished = null;

	protected MessageType $type = MessageType::Default;
	protected bool $notify = true;
	protected bool $dialogTitleAllowed = true;

	public function __construct(string $content)
	{
		$this->params = new Parameters();
		$this->buttons = new ButtonsParameter('buttons', []);
		$this->content = $content;
	}

	public function getType(): MessageType
	{
		return $this->type;
	}

	public function getContent(): string
	{
		return $this->content;
	}

	public function setContent(string $content): self
	{
		$this->content = $content;

		return $this;
	}

	public function addParam(Parameter $param): self
	{
		$this->params->add($param);

		return $this;
	}

	public function getParams(): array
	{
		return $this->params->getParametersArray();
	}

	public function setParams(Parameters $params): self
	{
		$this->params = $params;

		return $this;
	}

	public function addButton(
		string $title,
		string $text,
		?string $link,
		?string $command = null,
		?array $commandData = [],
		ButtonStyle $buttonStyle = ButtonStyle::Primary,
		bool $keepActive = false,
		ButtonAction $action = ButtonAction::Send,
	): self
	{
		$button = new Button(
			$title,
			$text,
			$link,
			$command,
			$commandData,
			$buttonStyle,
			action: $action,
		);

		$button->setKeepActive($keepActive);
		$this->buttons->addButton($button);
		$this->params->set($this->buttons);

		return $this;
	}

	public function getButtons(): ButtonsParameter
	{
		return $this->buttons;
	}

	public function setNotify(bool $notify): self
	{
		$this->notify = $notify;

		return $this;
	}

	public function getNotify(): bool
	{
		return $this->notify;
	}

	/**
	 * Whether this message may feed dialog title generation. A bot publication that
	 * is not an answer to a user turn (e.g. a static trigger message) opts out:
	 * ImBot::addMessage() would otherwise schedule a model call for a default-titled
	 * copilot chat.
	 */
	public function setDialogTitleAllowed(bool $allowed): self
	{
		$this->dialogTitleAllowed = $allowed;

		return $this;
	}

	public function isDialogTitleAllowed(): bool
	{
		return $this->dialogTitleAllowed;
	}

	public function setReplyId(?int $replyId): self
	{
		$param = new DefaultParameter('reply_id', $replyId);
		$this->params->set($param);

		return $this;
	}

	public function getReplyId(): ?int
	{
		$param = $this->params->get('reply_id');
		if ($param === null)
		{
			return null;
		}

		$value = $param->getValue();
		if (is_int($value))
		{
			return $value;
		}

		if (is_numeric($value))
		{
			return (int)$value;
		}

		return null;
	}

	/**
	 * @param SourceData[] $sources
	 */
	public function setSources(array $sources): self
	{
		$this->sources = $sources;

		return $this;
	}

	/** @return SourceData[] */
	public function getSources(): array
	{
		return $this->sources;
	}

	/**
	 * How the outbound files of this answer are split between the blocks of the answer and the file
	 * tail. Carried the way the sources are: the publication reads it off the message and has no
	 * other way to know what the answer is meant to show.
	 */
	public function setOutboundFileClassification(?OutboundFileClassificationDto $classification): self
	{
		$this->outboundFileClassification = $classification;

		return $this;
	}

	public function getOutboundFileClassification(): ?OutboundFileClassificationDto
	{
		return $this->outboundFileClassification;
	}

	/**
	 * Filled by the publication: what the answer that really reached the chat did with those files.
	 * Null means no answer showed a block of its own, and the tail step owns the whole set.
	 */
	public function setOutboundFileDeliveryReport(?OutboundFileDeliveryReportDto $report): self
	{
		$this->outboundFileDeliveryReport = $report;

		return $this;
	}

	public function getOutboundFileDeliveryReport(): ?OutboundFileDeliveryReportDto
	{
		return $this->outboundFileDeliveryReport;
	}

	/**
	 * The form of the feedback survey the answer has to carry. Travels with the message the way the
	 * sources do: the right to show it is decided long before the publication, and the publication
	 * only has to put the block it was given into the payload.
	 */
	public function setSurveyBlock(?BlockItem $surveyBlock): self
	{
		$this->surveyBlock = $surveyBlock;

		return $this;
	}

	public function getSurveyBlock(): ?BlockItem
	{
		return $this->surveyBlock;
	}

	/**
	 * Filled by the publication: whether the payload that reached the chat still carries the form.
	 * Null means no payload was published at all, and false means the assembly gave the form up -
	 * in both cases nobody is asked anything and the question must not be counted as shown.
	 */
	public function setSurveyBlockPublished(?bool $published): self
	{
		$this->surveyBlockPublished = $published;

		return $this;
	}

	public function isSurveyBlockPublished(): ?bool
	{
		return $this->surveyBlockPublished;
	}

	/**
	 * The gallery values of the classification, kept as accessors of their own for the callers that
	 * hand these two over separately.
	 *
	 * @param int[] $fileIds
	 */
	public function setGalleryFileIds(array $fileIds): self
	{
		return $this->setOutboundFileClassification(
			$this->buildClassification(galleryFileIds: $fileIds),
		);
	}

	/** @return int[] */
	public function getGalleryFileIds(): array
	{
		return $this->outboundFileClassification?->galleryFileIds ?? [];
	}

	public function setUndeliveredImageCount(int $count): self
	{
		return $this->setOutboundFileClassification(
			$this->buildClassification(undeliveredImageCount: $count),
		);
	}

	public function getUndeliveredImageCount(): int
	{
		return $this->outboundFileClassification?->undeliveredImageCount ?? 0;
	}

	/**
	 * A classification is immutable, so a single value handed over on its own is applied to a copy of
	 * the one the message already carries: the two accessors above are called one after another, and
	 * neither may take the value of the other away.
	 *
	 * @param int[]|null $galleryFileIds
	 */
	private function buildClassification(
		?array $galleryFileIds = null,
		?int $undeliveredImageCount = null,
	): OutboundFileClassificationDto
	{
		$current = $this->outboundFileClassification;

		return new OutboundFileClassificationDto(
			galleryFileIds: $galleryFileIds ?? $current?->galleryFileIds ?? [],
			undeliveredImageCount: $undeliveredImageCount ?? $current?->undeliveredImageCount ?? 0,
			tailFileIds: $current?->tailFileIds ?? [],
			fileBlockFileIds: $current?->fileBlockFileIds ?? [],
			fallbackReasons: $current?->fallbackReasons ?? [],
		);
	}
}
