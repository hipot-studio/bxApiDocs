<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Timeline\Item\Activity\StaffTrack;

use Bitrix\Crm\Activity\Provider\StaffTrack\Visit as VisitActivityProvider;
use Bitrix\Crm\Controller\Timeline\StaffTrackVisit as StaffTrackVisitController;
use Bitrix\Crm\Service\Timeline\Context;
use Bitrix\Crm\Service\Timeline\Item\Activity;
use Bitrix\Crm\Service\Timeline\Layout;
use Bitrix\Crm\Service\Timeline\Layout\Action\JsEvent;
use Bitrix\Crm\Service\Timeline\Layout\Action\Redirect;
use Bitrix\Crm\Service\Timeline\Layout\Action\RunAjaxAction;
use Bitrix\Crm\Service\Timeline\Layout\Body\CalendarLogo;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\ContentBlockWithTitle;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\EditableDate;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\EditableDescription;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\Link;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\Text;
use Bitrix\Crm\Service\Timeline\Layout\Common\Icon;
use Bitrix\Crm\Service\Timeline\Layout\Footer\Button;
use Bitrix\Crm\Service\Timeline\Layout\Header\Tag;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Uri;
use CCrmOwnerType;

/**
 * The card of the activity «Visit» in the timeline of a deal: the copy of a visit of the module of visits
 * (stafftrack), read from SETTINGS of the activity ({@see VisitActivityProvider::SETTINGS_SNAPSHOT}, contract
 * VISIT-SNAPSHOT).
 *
 * A visit not issued is edited from the card while the module of visits is on for the deal (AC-017, Р19): the date
 * and the comment in place, through the module of visits; the window, the address and the products in the form of the
 * module of visits (`StaffTrackVisit:Edit`, Р66). An issued visit is read only and has no «Delete» (AC-051, Р27); it
 * has the buttons of the result that only complete the activity (AC-033, Р38, Р60). Without the module of visits the
 * card is read only.
 */
class Visit extends Activity
{
	public const EDIT_EVENT = 'StaffTrackVisit:Edit';

	private const STATUS_DELIVERED = 'delivered';
	private const STATUS_NOT_DELIVERED = 'not_delivered';
	private const STATE_CANCELLED = 'cancelled';

	private const STAFFTRACK_VISIT_PROVIDER_CLASS = '\\Bitrix\\StaffTrack\\Public\\Provider\\Delivery\\VisitProvider';

	private ?array $menuState = null;

	protected function getActivityTypeId(): string
	{
		return 'StaffTrackVisit';
	}

	public function getIconCode(): ?string
	{
		return Icon::VISIT;
	}

	public function getTitle(): ?string
	{
		return $this->message('TITLE');
	}

	public function getLogo(): ?Layout\Body\Logo
	{
		$deadline = $this->getDeadline();

		return $deadline === null ? null : new CalendarLogo($deadline);
	}

	public function getTags(): ?array
	{
		$tag = $this->buildStatusTag();

		return $tag === null ? [] : ['status' => $tag];
	}

	public function getContentBlocks(): ?array
	{
		$isEditable = $this->isEditable();

		$blocks = [
			'date' => $this->buildDateBlock($isEditable),
			'dateMobile' => $this->buildPullMobileDateBlock(),
			'window' => $this->buildWindowBlock($isEditable),
			'address' => $this->buildAddressBlock($isEditable),
			'executor' => $this->buildExecutorBlock(),
		];

		foreach ($this->buildProductBlocks($isEditable) as $index => $productBlock)
		{
			$blocks['product' . $index] = $productBlock;
		}

		$blocks['comment'] = $this->buildCommentBlock($isEditable);

		return array_filter($blocks);
	}

	/**
	 * @return array<string, Button>
	 */
	public function getButtons(): array
	{
		if (!$this->hasResultButtons())
		{
			return [];
		}

		return [
			'success' => (new Button($this->message('BUTTON_SUCCESS') ?? '', Button::TYPE_PRIMARY))
				->setAction($this->getResultAction(StaffTrackVisitController::RESULT_SUCCESS))
				->setHideIfReadonly()
			,
			'failed' => (new Button($this->message('BUTTON_FAILED') ?? '', Button::TYPE_SECONDARY))
				->setAction($this->getResultAction(StaffTrackVisitController::RESULT_FAILED))
				->setHideIfReadonly()
			,
		];
	}

	/**
	 * The activity is changed only through the module of visits: no editor of the activity, no postponing, and no
	 * «Delete» for an issued visit (AC-051, Р27).
	 */
	public function getMenuItems(): array
	{
		$items = parent::getMenuItems();
		unset($items['edit'], $items['view'], $items['postpone']);

		if ($this->isIssued())
		{
			unset($items['delete']);
		}

		return $items;
	}

	/**
	 * The activity is completed by the buttons of the result only (Р60), a visit not issued is cancelled by the
	 * deletion of its activity.
	 */
	protected function getCompleteButton(): ?Layout\Header\ChangeStreamButton
	{
		return null;
	}

	/**
	 * The state of the item «Visit» of the menu of the deal, {@see
	 * \Bitrix\StaffTrack\Public\Provider\Delivery\VisitProvider::menuState()}: the section of visits is on, has zones
	 * and is allowed by the tariff.
	 *
	 * @return array{isAvailable: bool, isTariffRestricted: bool}
	 */
	protected function menuState(int $dealId): array
	{
		if (!VisitActivityProvider::isAvailable())
		{
			return ['isAvailable' => false, 'isTariffRestricted' => false];
		}

		$class = self::STAFFTRACK_VISIT_PROVIDER_CLASS;

		return (new $class($this->getContext()->getUserId()))->menuState($dealId);
	}

	/**
	 * Whether the module of visits is installed: without it the card is read only and has no buttons.
	 */
	protected function isStaffTrackInstalled(): bool
	{
		return VisitActivityProvider::isAvailable();
	}

	/**
	 * The copy of the visit, contract VISIT-SNAPSHOT; empty when the activity has none.
	 */
	protected function getSnapshot(): array
	{
		$settings = $this->getAssociatedEntityModel()?->get('SETTINGS');
		$snapshot = is_array($settings) ? ($settings[VisitActivityProvider::SETTINGS_SNAPSHOT] ?? null) : null;

		return is_array($snapshot) ? $snapshot : [];
	}

	private function getVisitId(): int
	{
		return (int)($this->getAssociatedEntityModel()?->get('ASSOCIATED_ENTITY_ID') ?? 0);
	}

	private function isIssued(): bool
	{
		return ($this->getSnapshot()['isIssued'] ?? false) === true;
	}

	private function isCancelled(): bool
	{
		return ($this->getSnapshot()['state'] ?? null) === self::STATE_CANCELLED;
	}

	private function isEditable(): bool
	{
		if (
			!$this->isScheduled()
			|| $this->getContext()->getType() === Context::MOBILE
			|| $this->isIssued()
			|| $this->isCancelled()
			|| $this->getSnapshot() === []
			|| $this->getVisitId() <= 0
			|| $this->getContext()->getEntityTypeId() !== CCrmOwnerType::Deal
			|| !$this->hasUpdatePermission()
		)
		{
			return false;
		}

		$state = $this->getMenuState();

		return $state['isAvailable'] && !$state['isTariffRestricted'];
	}

	private function hasResultButtons(): bool
	{
		return $this->isScheduled()
			&& $this->isIssued()
			&& !$this->isCancelled()
			&& $this->getContext()->getEntityTypeId() === CCrmOwnerType::Deal
			&& $this->isStaffTrackInstalled()
		;
	}

	/**
	 * @return array{isAvailable: bool, isTariffRestricted: bool}
	 */
	private function getMenuState(): array
	{
		if ($this->menuState === null)
		{
			$state = $this->menuState($this->getContext()->getEntityId());
			$this->menuState = [
				'isAvailable' => (bool)($state['isAvailable'] ?? false),
				'isTariffRestricted' => (bool)($state['isTariffRestricted'] ?? false),
			];
		}

		return $this->menuState;
	}

	private function buildStatusTag(): ?Tag
	{
		if (!$this->isIssued() || $this->isCancelled())
		{
			return null;
		}

		return match ($this->getSnapshot()['deliveryStatus'] ?? null)
		{
			self::STATUS_DELIVERED => new Tag($this->message('STATUS_DELIVERED') ?? '', Tag::TYPE_SUCCESS),
			self::STATUS_NOT_DELIVERED => new Tag($this->message('STATUS_NOT_DELIVERED') ?? '', Tag::TYPE_FAILURE),
			default => new Tag($this->message('STATUS_PLANNED') ?? '', Tag::TYPE_PRIMARY),
		};
	}

	private function buildDateBlock(bool $isEditable): ?ContentBlock
	{
		$contextType = $this->getContext()->getType();
		if ($contextType === Context::MOBILE)
		{
			return $this->buildMobileDateBlock();
		}

		$date = $this->getVisitDate();
		if ($date === null)
		{
			return null;
		}

		$dateBlock = (new EditableDate())
			->setStyle(EditableDate::STYLE_PILL)
			->setWithTime(false)
			->setDate($date)
			->setBackgroundColor(EditableDate::BACKGROUND_COLOR_DEFAULT)
		;
		if ($isEditable)
		{
			$dateBlock->setAction(
				$this->getUpdateAction(StaffTrackVisitController::FIELD_DATE, (string)$this->getSnapshot()['date']),
			);
		}
		else
		{
			$dateBlock->setReadonly(true);
		}

		$block = $this->withTitle('DATE', $dateBlock);

		return $contextType === Context::PULL ? $block->setScopeWeb() : $block;
	}

	/**
	 * A pull payload is rendered by the web and by the mobile app: each keeps the date block of its own scope.
	 */
	private function buildPullMobileDateBlock(): ?ContentBlock
	{
		if ($this->getContext()->getType() !== Context::PULL)
		{
			return null;
		}

		return $this->buildMobileDateBlock()?->setScopeMobile();
	}

	/**
	 * The mobile app is read only and shows the date of a timestamp in the time zone of the device.
	 */
	private function buildMobileDateBlock(): ?ContentBlock
	{
		$date = $this->getMobileVisitDate();
		if ($date === null)
		{
			return null;
		}

		$dateBlock = (new EditableDate())
			->setStyle(EditableDate::STYLE_PILL)
			->setWithTime(false)
			->setDate($date)
			->setBackgroundColor(EditableDate::BACKGROUND_COLOR_DEFAULT)
			->setReadonly(true)
		;

		return $this->withTitle('DATE', $dateBlock);
	}

	private function buildWindowBlock(bool $isEditable): ?ContentBlock
	{
		$snapshot = $this->getSnapshot();
		$from = VisitValueFormatter::minutesAsTime($snapshot['windowFrom'] ?? null);
		$to = VisitValueFormatter::minutesAsTime($snapshot['windowTo'] ?? null);

		$window = match (true)
		{
			$from !== null && $to !== null => $this->message('WINDOW', ['#FROM#' => $from, '#TO#' => $to]),
			$from !== null => $this->message('WINDOW_FROM', ['#FROM#' => $from]),
			$to !== null => $this->message('WINDOW_TO', ['#TO#' => $to]),
			default => null,
		};
		if ($window === null || $window === '')
		{
			return null;
		}

		return $this->withTitle('WINDOW_TITLE', $this->valueBlock($window, $isEditable));
	}

	private function buildAddressBlock(bool $isEditable): ?ContentBlock
	{
		$address = trim((string)($this->getSnapshot()['address'] ?? ''));
		if ($address === '')
		{
			return null;
		}

		return $this->withTitle('ADDRESS', $this->valueBlock($address, $isEditable));
	}

	private function buildExecutorBlock(): ?ContentBlock
	{
		$snapshot = $this->getSnapshot();
		if ($snapshot === [])
		{
			return null;
		}

		$driverId = (int)($snapshot['driverId'] ?? 0);
		$user = $driverId > 0 ? $this->getUserData($driverId) : [];
		$name = $user['FORMATTED_NAME'] ?? null;
		if (!is_string($name) || $name === '')
		{
			return $this->withTitle(
				'EXECUTOR',
				(new Text())->setValue($this->message('EXECUTOR_NOT_ASSIGNED'))->setColor(Text::COLOR_BASE_90),
			);
		}

		// the broker of users gives the profile as an Uri
		$profileUrl = (string)($user['SHOW_URL'] ?? '');
		if ($profileUrl === '')
		{
			return $this->withTitle('EXECUTOR', (new Text())->setValue($name)->setColor(Text::COLOR_BASE_90));
		}

		return $this->withTitle(
			'EXECUTOR',
			(new Link())->setValue($name)->setAction(new Redirect(new Uri($profileUrl))),
		);
	}

	/**
	 * @return list<ContentBlock>
	 */
	private function buildProductBlocks(bool $isEditable): array
	{
		$products = $this->getSnapshot()['products'] ?? [];
		if (!is_array($products))
		{
			return [];
		}

		$blocks = [];
		foreach ($products as $product)
		{
			$text = is_array($product) ? $this->productText($product) : null;
			if ($text === null)
			{
				continue;
			}

			$block = (new ContentBlockWithTitle())
				->setInline()
				->setContentBlock($this->valueBlock($text, $isEditable))
			;
			if ($blocks === [])
			{
				$block->setTitle($this->message('PRODUCTS'));
			}

			$blocks[] = $block;
		}

		return $blocks;
	}

	private function buildCommentBlock(bool $isEditable): ?ContentBlock
	{
		$comment = (string)($this->getSnapshot()['comment'] ?? '');
		if ($comment === '' && !$isEditable)
		{
			return null;
		}

		$block = (new EditableDescription())
			->setHeaderText($this->message('COMMENT'))
			->setText(self::bbCodeOfPlainText($comment))
			->setEditable($isEditable)
			->setHeight(EditableDescription::HEIGHT_SHORT)
		;
		if ($isEditable)
		{
			$block->setAction($this->getUpdateAction(StaffTrackVisitController::FIELD_COMMENT, $comment));
		}

		return $block;
	}

	/**
	 * The comment is plain text, the block reads BBCode: the brackets become the entities BBCode shows literally, so
	 * the text of the comment never turns into tags.
	 */
	private static function bbCodeOfPlainText(string $text): string
	{
		return str_replace(['[', ']'], ['&#91;', '&#93;'], $text);
	}

	private function productText(array $product): ?string
	{
		$name = trim((string)($product['name'] ?? ''));
		if ($name === '')
		{
			return null;
		}

		$quantity = (float)($product['quantity'] ?? 0);
		$measure = trim((string)($product['measure'] ?? ''));
		$amount = VisitValueFormatter::quantity($quantity);
		if ($measure !== '')
		{
			$amount .= ' ' . $measure;
		}

		$text = (string)$this->message('PRODUCT', ['#NAME#' => $name, '#QUANTITY#' => $amount]);
		if (($product['isDeletedFromDeal'] ?? false) === true)
		{
			$text = (string)$this->message('PRODUCT_DELETED_FROM_DEAL', ['#PRODUCT#' => $text]);
		}

		return $text;
	}

	/**
	 * A value edited in the form of the module of visits: a link opening the form, or a text when read only.
	 */
	private function valueBlock(string $value, bool $isEditable): ContentBlock
	{
		if (!$isEditable)
		{
			return (new Text())->setValue($value)->setColor(Text::COLOR_BASE_90);
		}

		return (new Link())
			->setValue($value)
			->setAction((new JsEvent(self::EDIT_EVENT))->addActionParamInt('visitId', $this->getVisitId()))
		;
	}

	private function withTitle(string $titleCode, ContentBlock $contentBlock): ContentBlockWithTitle
	{
		return (new ContentBlockWithTitle())
			->setInline()
			->setTitle($this->message($titleCode))
			->setContentBlock($contentBlock)
		;
	}

	private function getUpdateAction(string $field, string $expected): RunAjaxAction
	{
		return (new RunAjaxAction(StaffTrackVisitController::ACTION_NAME_UPDATE))
			->addActionParamInt('activityId', $this->getActivityId())
			->addActionParamInt('ownerTypeId', $this->getContext()->getEntityTypeId())
			->addActionParamInt('ownerId', $this->getContext()->getEntityId())
			->addActionParamString('field', $field)
			->addActionParamString('expected', $expected)
		;
	}

	private function getResultAction(string $result): RunAjaxAction
	{
		return (new RunAjaxAction(StaffTrackVisitController::ACTION_NAME_COMPLETE_WITH_RESULT))
			->addActionParamInt('activityId', $this->getActivityId())
			->addActionParamInt('ownerTypeId', $this->getContext()->getEntityTypeId())
			->addActionParamInt('ownerId', $this->getContext()->getEntityId())
			->addActionParamString('result', $result)
			->setAnimation(Layout\Action\Animation::disableItem()->setForever())
		;
	}

	/**
	 * The date of the visit at the midnight of the user: the pill shows a server timestamp in the time of the user, as
	 * the dates of the other activities. The user is the one of the context, not of the process: an agent that sends
	 * the events of the visits builds the card for their author, and the offset is the one on the date of the visit.
	 */
	private function getVisitDate(): ?DateTime
	{
		$midnight = $this->getServerMidnight();
		if ($midnight === null)
		{
			return null;
		}

		$offset = \CTimeZone::GetOffset($this->getContext()->getUserId(), false, $midnight);

		return DateTime::createFromTimestamp($midnight->getTimestamp() - $offset);
	}

	/**
	 * The date of the visit at the midnight of the server.
	 */
	private function getServerMidnight(): ?DateTime
	{
		$date = $this->getSnapshot()['date'] ?? null;
		if (!is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1)
		{
			return null;
		}

		try
		{
			return new DateTime($date . ' 00:00:00', 'Y-m-d H:i:s');
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	/**
	 * The noon of the visit date in the time zone of the user (of the server for a pull, built for every user):
	 * the device shows the visit date while its time zone differs from that one by less than 12 hours.
	 */
	private function getMobileVisitDate(): ?DateTime
	{
		$midnight = $this->getServerMidnight();
		if ($midnight === null)
		{
			return null;
		}

		$userOffset =
			$this->getContext()->getType() === Context::MOBILE
				? (int)\CTimeZone::GetOffset($this->getContext()->getUserId(), false, $midnight)
				: 0
		;

		return DateTime::createFromTimestamp($midnight->getTimestamp() - $userOffset + 12 * 3600);
	}

	private function message(string $code, array $replace = []): ?string
	{
		return Loc::getMessage('CRM_TIMELINE_ITEM_STAFFTRACK_VISIT_' . $code, $replace);
	}
}
