<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Activity\Provider\Dictionary;

use Bitrix\Crm\V2\Internal\Service\Activity\Provider\Capability\BadgeCapabilityInterface;
use Bitrix\Crm\V2\Internal\Service\Activity\Provider\Capability\CalendarCapabilityInterface;
use Bitrix\Crm\V2\Internal\Service\Activity\Provider\Capability\CompletionCapabilityInterface;
use Bitrix\Crm\V2\Internal\Service\Activity\Provider\Capability\PingCapabilityInterface;
use Bitrix\Crm\V2\Internal\Service\Activity\Provider\Capability\TimelineCapabilityInterface;
use Bitrix\Crm\V2\Internal\Service\Activity\Provider\ProviderDescriptor;
use Bitrix\Crm\V2\Internal\Service\Activity\Provider\TimelineParticipationInterface;
use Bitrix\Main\ArgumentException;

/**
 * The codes of the capabilities the dictionary of providers publishes, in the order an entry lists them.
 *
 * THE LIST IS CLOSED. A capability of the registry without a case here is not published: the subscription to
 * the scope operations is declared by every legacy provider alike and tells them apart in nothing, and the
 * hooks of the lifecycle, of the associated entity and of the rights have no contract a client could observe.
 * Adding a code later is a compatible extension, taking a published one away is not.
 *
 * A CODE FOLLOWS THE DECLARATION OF THE DESCRIPTOR, never the provider object: the wrapper of a legacy provider
 * implements every capability interface at once, so asking the object would give each legacy provider all of
 * the codes.
 *
 * @internal
 */
enum CapabilityCode: string
{
	case Calendar = 'calendar';
	case Completion = 'completion';
	case Ping = 'ping';
	case Badge = 'badge';
	case Timeline = 'timeline';

	/**
	 * Whether the registry attributes the capability of this code to the provider. Taking part in the timeline
	 * is not a capability of the descriptor but membership in one of the timeline maps, so that code also
	 * follows the participants the registry answers.
	 *
	 * @throws ArgumentException when the capabilities declared by the descriptor cannot be resolved.
	 */
	public function isAttributedTo(ProviderDescriptor $descriptor, TimelineParticipationInterface $timeline): bool
	{
		return match ($this)
		{
			self::Calendar => $descriptor->hasCapability(CalendarCapabilityInterface::class),
			self::Completion => $descriptor->hasCapability(CompletionCapabilityInterface::class),
			self::Ping => $descriptor->hasCapability(PingCapabilityInterface::class),
			self::Badge => $descriptor->hasCapability(BadgeCapabilityInterface::class),
			self::Timeline => isset($timeline->getTimelineParticipants()[$descriptor->getId()])
				|| $descriptor->hasCapability(TimelineCapabilityInterface::class),
		};
	}
}
