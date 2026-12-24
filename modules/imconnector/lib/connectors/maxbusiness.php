<?php

namespace Bitrix\ImConnector\Connectors;

use Bitrix\ImConnector\Error;
use Bitrix\ImConnector\Library;
use Bitrix\ImConnector\Model;
use Bitrix\ImConnector\Result;
use Bitrix\ImConnector\Status;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

class MaxBusiness extends Base
{
	/** The states of the channel. */
	public const
		CONNECTION_STATE_NOT_CONNECTED = 'not_connected',
		CONNECTION_STATE_AWAITING_CONFIRMATION = 'awaiting_confirmation',
		CONNECTION_STATE_ACTIVE = 'active',
		CONNECTION_STATE_GRACE_PERIOD = 'grace_period',
		CONNECTION_STATE_BLOCKED = 'blocked',
		CONNECTION_STATE_TERMINATED = 'terminated',
		CONNECTION_STATE_ACCESS_REVOKED = 'access_revoked',
		CONNECTION_STATE_ERROR = 'error'
	;

	/** The states of an organization the revoked partner access is read from. */
	public const
		ORGANIZATION_STATE_TOKEN_REVOKED = 'token_revoked',
		ORGANIZATION_STATE_PARTNER_CANCELLED = 'partner_cancelled'
	;

	/**
	 * A withdrawn access and a cancelled partner integration leave the administrator the same thing
	 * to do — to allow the access anew — so the channel takes them apart no further than the
	 * gateway, which keeps the difference in the state of the organization and in its diagnostics.
	 */
	private const REVOKED_ORGANIZATION_STATES = [
		self::ORGANIZATION_STATE_TOKEN_REVOKED,
		self::ORGANIZATION_STATE_PARTNER_CANCELLED,
	];

	/** The states of an account the channel has a state of its own for; any other reads as an error. */
	public const
		ACCOUNT_STATE_PENDING = 'pending',
		ACCOUNT_STATE_ACTIVE = 'active'
	;

	/**
	 * The values of the axis of the lifecycle the channel has a state of its own for. The axis is
	 * moved by the partner notifications of MAX alone, and `accepted` is not here on purpose: an
	 * accepted account leaves the decision to the axis of the subscription, exactly as `unknown`
	 * does. Declared here because the module of the gateway is not installed on a portal.
	 */
	public const
		ACCOUNT_LIFECYCLE_UNKNOWN = 'unknown',
		ACCOUNT_LIFECYCLE_AWAITING = 'awaiting',
		ACCOUNT_LIFECYCLE_BLOCKED = 'blocked',
		ACCOUNT_LIFECYCLE_TERMINATED = 'terminated'
	;

	/**
	 * Codes of the gateway the portal reads states out of. Declared here because the module of the
	 * gateway is not installed on a portal and the codes travel over the wire.
	 */
	public const
		ERROR_ORG_NOT_CONNECTED = 'ERROR_MAXB_ORG_NOT_CONNECTED',
		ERROR_TOKEN_REVOKED = 'ERROR_MAXB_TOKEN_REVOKED',
		ERROR_ACCOUNT_ALREADY_BOUND = 'ERROR_MAXB_ACCOUNT_ALREADY_BOUND'
	;

	/** Diagnostics reported when the answer of the gateway leaves no code of its own. */
	public const ERROR_STATE_NOT_RESOLVED = 'ERROR_MAXB_STATE_NOT_RESOLVED';

	/** An edit or a removal naming a client the line has never seen is skipped with this code. */
	public const ERROR_CLIENT_NOT_KNOWN = 'ERROR_MAXB_CLIENT_NOT_KNOWN';

	/**
	 * Refusals of the gateway that report a state of the channel rather than a failed call.
	 *
	 * A revoked access is refused before the accounts are read at all, so it arrives as this code
	 * and never as the state of the organization of a successful read.
	 */
	private const REFUSAL_STATES = [
		self::ERROR_ORG_NOT_CONNECTED => self::CONNECTION_STATE_NOT_CONNECTED,
		self::ERROR_TOKEN_REVOKED => self::CONNECTION_STATE_ACCESS_REVOKED,
	];

	/** Keys of the state of the channel inside the serialized data of the status. */
	public const
		DATA_CONNECTION_STATE = 'connectionState',
		DATA_ERROR_CODE = 'errorCode',
		DATA_ACCOUNT = 'account',
		DATA_B2B_SUBSCRIPTION_STATE = 'b2bSubscriptionState',
		DATA_STATE_REVISION = 'stateRevision',
		DATA_GATEWAY_STATE_VERSION = 'gatewayStateVersion'
	;

	/** Key of the version of the state in a command and in an answer of the gateway. */
	public const GATEWAY_STATE_VERSION_KEY = 'stateVersion';

	/**
	 * States of the subscription of B2B events the gateway keeps for the account. `restored` means
	 * MAX dropped the subscription and the events of the gap are lost; `failing` means no event
	 * reaches the line at all. Declared here because the module of the gateway is not installed on
	 * a portal.
	 */
	public const
		B2B_SUBSCRIPTION_NONE = 'none',
		B2B_SUBSCRIPTION_ACTIVE = 'active',
		B2B_SUBSCRIPTION_RESTORED = 'restored',
		B2B_SUBSCRIPTION_FAILING = 'failing'
	;

	private const B2B_SUBSCRIPTION_STATES = [
		self::B2B_SUBSCRIPTION_NONE,
		self::B2B_SUBSCRIPTION_ACTIVE,
		self::B2B_SUBSCRIPTION_RESTORED,
		self::B2B_SUBSCRIPTION_FAILING,
	];

	/**
	 * Fields of a snapshot of an account printed as they are. The axes of the account and the line it
	 * holds are left out: those are read by the code and never printed.
	 */
	private const ACCOUNT_PRINTED_FIELDS = [
		'maxUserId',
		'name',
		'phone',
		'plan',
		self::ACCOUNT_LINE_TITLE,
	];

	/** Name of the line holding an account, added by the form for printing and never stored. */
	public const ACCOUNT_LINE_TITLE = 'boundLineTitle';

	/**
	 * The channel reads as configured while MAX keeps delivering to it: `isConfigured()` is
	 * `ACTIVE && CONNECTION && REGISTER`, and both of the latter are left set by the active state
	 * and by the grace period alone. A grace period is a warning about the payment and not a broken
	 * channel: messages of the clients keep arriving, and a channel taken apart for it would lose
	 * them.
	 *
	 * The error flag marks the states the portal has no answer to: a block and a termination are
	 * answered in MAX, while a revoked access is answered by a fresh authorization in the form.
	 */
	private const STATUS_FLAGS = [
		self::CONNECTION_STATE_NOT_CONNECTED => ['connection' => false, 'register' => false, 'error' => false],
		self::CONNECTION_STATE_AWAITING_CONFIRMATION => ['connection' => true, 'register' => false, 'error' => false],
		self::CONNECTION_STATE_ACTIVE => ['connection' => true, 'register' => true, 'error' => false],
		self::CONNECTION_STATE_GRACE_PERIOD => ['connection' => true, 'register' => true, 'error' => false],
		self::CONNECTION_STATE_BLOCKED => ['connection' => false, 'register' => false, 'error' => true],
		self::CONNECTION_STATE_TERMINATED => ['connection' => false, 'register' => false, 'error' => true],
		self::CONNECTION_STATE_ACCESS_REVOKED => ['connection' => false, 'register' => false, 'error' => false],
		self::CONNECTION_STATE_ERROR => ['connection' => false, 'register' => false, 'error' => true],
	];

	/** Seconds the state of a line is asked of the gateway after a command of it found the lock held. */
	private const STATE_REDELIVERY_DELAY = 10;

	/** Times the state of a line is asked of the gateway before the reconciliation is left to tell it. */
	private const STATE_REDELIVERY_ATTEMPTS = 5;

	/** Conditional writes of the state a request makes before it leaves the state to the gateway. */
	private const STATE_WRITE_ATTEMPTS = 5;

	/**
	 * Code the gateway refuses a command it does not offer the portal with: a gateway older than the
	 * command of the state of one line knows the command under no name.
	 */
	private const GATEWAY_ERROR_COMMAND_NOT_ALLOWED = 'COMMAND_NOT_ALLOWED';

	public function needProxy(): bool
	{
		return false;
	}

	//region Input

	/**
	 * The chat of the connector is the client of MAX and not the dialog: an outgoing message is sent
	 * by the user_id of the client, and the dialog of a first message written from the portal is not
	 * known before it is sent. Keying the chat by the dialog would part that message and the answer
	 * of the client into two chats of the line.
	 *
	 * @param array $message
	 * @param int $line
	 *
	 * @return Result
	 */
	public function processingInputNewMessage($message, $line): Result
	{
		return parent::processingInputNewMessage($this->bindChatToClient($message), $line);
	}

	/**
	 * An edit lands on the message it names by `CONNECTOR_MID`, and an edit older than the window
	 * of the gateway may name a client the line has never seen: nobody is made of it.
	 *
	 * @param array $message
	 * @param int $line
	 *
	 * @return Result
	 */
	public function processingInputUpdateMessage($message, $line): Result
	{
		$message = $this->bindChatToClient($message);

		$client = $this->findKnownClient($message);
		if (!$client->isSuccess())
		{
			return $client;
		}

		return parent::processingInputUpdateMessage($message, $line);
	}

	/**
	 * A removal brings the mid and the client and nothing else, so the client is found and never
	 * written: a profile rebuilt of it would lose the name of the client.
	 *
	 * @param array $message
	 * @param int $line
	 *
	 * @return Result
	 */
	public function processingInputDelMessage($message, $line): Result
	{
		$message = $this->bindChatToClient($message);

		$result = $this->findKnownClient($message);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$message['user'] = (int)$result->getResult()['ID'];
		$message['chat'] = $this->processingChat($message['chat']);
		$result->setResult($message);

		return $result;
	}

	private function bindChatToClient($message): array
	{
		$message = is_array($message) ? $message : [];
		$client = (string)($message['user']['id'] ?? '');
		if ($client !== '')
		{
			$message['chat'] = is_array($message['chat'] ?? null) ? $message['chat'] : [];
			$message['chat']['id'] = $client;
		}

		return $message;
	}

	private function findKnownClient(array $message): Result
	{
		$result = new Result();

		$user = is_array($message['user'] ?? null) ? $message['user'] : [];
		$found = Library::isEmpty($user['id'] ?? null) ? null : $this->getUserByUserCode($user);

		if ($found === null || !$found->isSuccess())
		{
			$result->addError(new Error(
				'The client of MAX is not known to the portal',
				self::ERROR_CLIENT_NOT_KNOWN,
				__METHOD__,
				['user' => $user['id'] ?? null]
			));

			return $result;
		}

		$result->setResult($found->getResult());

		return $result;
	}

	//endregion

	/**
	 * The first match wins: a revoked access outranks the axes of the account, whose snapshot is
	 * stale once the access of the organization is gone.
	 *
	 * The limit of the account is no part of this: a spent limit forbids writing to a client first
	 * and leaves everything else of the channel working, so it reaches the form as a warning of its
	 * own and never as a state of the channel.
	 *
	 * @param Result $answer Answer of the gateway the state is read from.
	 * @param string $organizationState State of the organization the gateway reported.
	 * @param array|null $boundAccount Snapshot of the account of this line, `null` when it holds none.
	 *
	 * @return array `CONNECTION_STATE` and the `ERROR_CODE` accompanying it.
	 */
	public function resolveConnectionState(
		Result $answer,
		string $organizationState = '',
		?array $boundAccount = null
	): array
	{
		if (!$answer->isSuccess())
		{
			$code = $this->readCallErrorCode($answer);

			return isset(self::REFUSAL_STATES[$code])
				? $this->makeConnectionState(self::REFUSAL_STATES[$code])
				: $this->makeConnectionState(self::CONNECTION_STATE_ERROR, $code)
			;
		}

		if (!is_array($answer->getResult()))
		{
			return $this->makeConnectionState(self::CONNECTION_STATE_ERROR, self::ERROR_STATE_NOT_RESOLVED);
		}

		if (empty($boundAccount))
		{
			return $this->makeConnectionState(self::CONNECTION_STATE_NOT_CONNECTED);
		}

		if (in_array($organizationState, self::REVOKED_ORGANIZATION_STATES, true))
		{
			return $this->makeConnectionState(self::CONNECTION_STATE_ACCESS_REVOKED);
		}

		return $this->resolveAccountState($boundAccount);
	}

	/**
	 * A failed call that is no refusal of the gateway — a transport failure, a temporary error of
	 * MAX, an answer nobody can read — tells nothing about the channel, and a working channel must
	 * not be taken off the line for it.
	 *
	 * @param Result $answer Answer of the gateway to the read of the accounts.
	 *
	 * @return bool Whether the answer reports a state of the channel at all.
	 */
	public function isChannelStateReported(Result $answer): bool
	{
		if ($answer->isSuccess())
		{
			return is_array($answer->getResult());
		}

		return isset(self::REFUSAL_STATES[$this->readCallErrorCode($answer)]);
	}

	/**
	 * The axes of the account in the order of the map, the first match winning: the lifecycle the
	 * partner notifications of MAX move, then the grace period, then the subscription.
	 *
	 * An account no notification has reached yet carries an unknown lifecycle, and that worsens
	 * nothing: the decision is left to the axis of the subscription, exactly as it was for a channel
	 * connected before the very first notification.
	 *
	 * @param array $account Snapshot of the account of this line.
	 *
	 * @return array `CONNECTION_STATE` and the `ERROR_CODE` accompanying it.
	 */
	private function resolveAccountState(array $account): array
	{
		$lifecycle = (string)($account['lifecycleState'] ?? '');
		$subscription = (string)($account['state'] ?? '');

		if ($lifecycle === '')
		{
			$lifecycle = self::ACCOUNT_LIFECYCLE_UNKNOWN;
		}

		if ($lifecycle === self::ACCOUNT_LIFECYCLE_TERMINATED)
		{
			return $this->makeConnectionState(self::CONNECTION_STATE_TERMINATED);
		}

		if ($lifecycle === self::ACCOUNT_LIFECYCLE_BLOCKED)
		{
			return $this->makeConnectionState(self::CONNECTION_STATE_BLOCKED);
		}

		$hasGracePeriod = (int)($account['graceUntil'] ?? 0) > time();

		// a subscription that has not begun is no error: the termination and the block above have
		// already taken the harmful values of the lifecycle away. A grace period still running
		// outranks it, though — the channel works, and nobody is waiting for MAX there. An account
		// MAX has not accepted yet obeys no grace period: it must never look like a working one
		if (
			$lifecycle === self::ACCOUNT_LIFECYCLE_AWAITING
			|| ($subscription === self::ACCOUNT_STATE_PENDING && !$hasGracePeriod)
		)
		{
			return $this->makeConnectionState(self::CONNECTION_STATE_AWAITING_CONFIRMATION);
		}

		// the grace period comes after the block: a blocked account stays blocked through it
		if ($hasGracePeriod)
		{
			return $this->makeConnectionState(self::CONNECTION_STATE_GRACE_PERIOD);
		}

		if ($subscription === self::ACCOUNT_STATE_ACTIVE)
		{
			return $this->makeConnectionState(self::CONNECTION_STATE_ACTIVE);
		}

		// an expired account, an unavailable one and an unknown state alike: never "not connected"
		return $this->makeConnectionState(
			self::CONNECTION_STATE_ERROR,
			$subscription === '' ? self::ERROR_STATE_NOT_RESOLVED : $subscription
		);
	}

	/**
	 * A snapshot of an account reaches the portal two ways — the form reads it of the gateway, and
	 * the command of the gateway brings it — and both end in the data of the status the form prints
	 * as they are. So the encoding belongs to the boundary the snapshot crosses, and the fields of it
	 * to one list: two lists part the day a field is added to one of them.
	 *
	 * @param array $account Snapshot of an account as the gateway reported it.
	 *
	 * @return array
	 */
	public function escapeAccount(array $account): array
	{
		foreach (self::ACCOUNT_PRINTED_FIELDS as $field)
		{
			if (isset($account[$field]))
			{
				$account[$field] = htmlspecialcharsbx((string)$account[$field]);
			}
		}

		return $account;
	}

	/**
	 * `Status::setData()` replaces the whole set, so the data are read, the keys of this connector
	 * are patched and the set is written back: nothing else keeps the neighbouring keys.
	 *
	 * Every change of the state moves its revision on, so a snapshot read before the change can be
	 * told from the state it would be written over.
	 *
	 * The snapshot is kept in the one form both of its sources bring: the name of the line is an
	 * addition of the form for printing the list, the command of the gateway carries none, and a
	 * snapshot stored with it would read as a change every time the other source repeats it.
	 *
	 * @param Status $status Status of the pair connector and line.
	 * @param array $connectionState Result of `resolveConnectionState()`.
	 * @param array|null $boundAccount Snapshot of the account of this line, `null` when it holds none.
	 * @param int|null $gatewayStateVersion Version of the state the gateway gave the snapshot, `null`
	 * when it gave none. The version alone is no change of the state and does not move the revision.
	 *
	 * @return Status
	 */
	public function applyConnectionState(
		Status $status,
		array $connectionState,
		?array $boundAccount = null,
		?int $gatewayStateVersion = null
	): Status
	{
		$state = (string)($connectionState[self::DATA_CONNECTION_STATE] ?? '');
		if (!isset(self::STATUS_FLAGS[$state]))
		{
			$state = self::CONNECTION_STATE_ERROR;
		}

		$flags = self::STATUS_FLAGS[$state];
		$subscriptionState = $this->readB2bSubscriptionState($boundAccount);
		if ($boundAccount !== null)
		{
			unset($boundAccount[self::ACCOUNT_LINE_TITLE]);
		}

		$before = $status->getData();
		$before = is_array($before) ? $before : [];
		$data = $before;
		$data[self::DATA_CONNECTION_STATE] = $state;
		$data[self::DATA_ERROR_CODE] = $connectionState[self::DATA_ERROR_CODE] ?? null;
		$data[self::DATA_ACCOUNT] = $boundAccount;
		$data[self::DATA_B2B_SUBSCRIPTION_STATE] = $subscriptionState;

		// a subscription that cannot be made anew leaves the line without a single message of MAX,
		// while the state of the account is kept for the form to tell the two causes apart
		$flagsAfter = [
			$flags['connection'],
			$flags['register'],
			$flags['error'] || $subscriptionState === self::B2B_SUBSCRIPTION_FAILING,
		];
		$flagsBefore = [$status->getConnection(), $status->getRegister(), $status->getError()];

		if ($flagsAfter !== $flagsBefore || serialize($data) !== serialize($before))
		{
			$data[self::DATA_STATE_REVISION] = $this->readStateRevision($status) + 1;
		}

		$storedVersion = $this->readGatewayStateVersion($status);
		if ($gatewayStateVersion !== null && ($storedVersion === null || $gatewayStateVersion > $storedVersion))
		{
			$data[self::DATA_GATEWAY_STATE_VERSION] = $gatewayStateVersion;
		}

		return $status
			->setConnection($flagsAfter[0])
			->setRegister($flagsAfter[1])
			->setError($flagsAfter[2])
			->setData($data)
		;
	}

	/**
	 * The gateway gives every state of an account it sends a version that only grows, and the
	 * versions of two accounts are taken off one clock: an account taking a line comes out newer
	 * than every state the account that left it has sent, and a line left without an account is
	 * answered with the version of that moment. A command the queue of the gateway took before
	 * the binding or the unbinding and delivered after it carries a lower version than the one the
	 * line holds, and is older than the state written since.
	 *
	 * A gateway of an earlier slice sends no version, and its command is taken as it always was.
	 *
	 * @param mixed $payload A command of the state or an answer of the gateway.
	 *
	 * @return int|null The version, `null` when the payload carries none.
	 */
	public static function parseGatewayStateVersion(mixed $payload): ?int
	{
		if (!is_array($payload) || !array_key_exists(self::GATEWAY_STATE_VERSION_KEY, $payload))
		{
			return null;
		}

		$version = $payload[self::GATEWAY_STATE_VERSION_KEY];
		if (is_int($version))
		{
			return $version >= 0 ? $version : null;
		}

		return is_string($version) && preg_match('/^\d{1,18}$/', $version) ? (int)$version : null;
	}

	/**
	 * @param Status $status Status of the pair connector and line.
	 *
	 * @return int|null Version of the state of the gateway the line holds, `null` when none is held.
	 */
	public function readGatewayStateVersion(Status $status): ?int
	{
		$data = $status->getData();
		$version = is_array($data) ? ($data[self::DATA_GATEWAY_STATE_VERSION] ?? null) : null;

		return is_int($version) ? $version : null;
	}

	/**
	 * An equal version is a repeat of the same state and is taken: the reconciliation repeats the
	 * state of every bound line, and its repeat must reach a line that lost the state meanwhile.
	 *
	 * @param Status $status Status of the pair connector and line.
	 * @param int|null $gatewayStateVersion Version a command or an answer of the gateway carries.
	 *
	 * @return bool Whether the state is older than the one the line holds.
	 */
	public function isGatewayStateOutdated(Status $status, ?int $gatewayStateVersion): bool
	{
		$stored = $this->readGatewayStateVersion($status);

		return $gatewayStateVersion !== null && $stored !== null && $gatewayStateVersion < $stored;
	}

	/**
	 * Writes the version the gateway answered a binding or an unbinding with, before the state of
	 * the line is written at all: a command the gateway queued before it and delivers at any moment
	 * after it must find the version already there.
	 *
	 * No lock of the state is taken: a form waiting for it behind a long command would leave the
	 * version unwritten. The write is a conditional update of the row instead, made only over the
	 * very data it was computed from and only with a version newer than the stored one, so it is
	 * monotonic in the storage itself. The writers holding the lock write the same way, see
	 * `writeState()`, so a command that has checked its version before this write and saves after
	 * it finds the row changed and checks its version anew. The revision is moved on as well, so a
	 * snapshot of the form read before is not written over it.
	 *
	 * @param Status $status Status of the pair connector and line.
	 * @param int $gatewayStateVersion Version of the answer of the gateway.
	 *
	 * @return void
	 */
	public function recordGatewayStateVersion(Status $status, int $gatewayStateVersion): void
	{
		$this->recordGatewayAnswer($status, $gatewayStateVersion, null);
	}

	/**
	 * Writes the empty state of the line together with the version the gateway answered a
	 * successful unbinding with, in the same conditional write as `recordGatewayStateVersion()`
	 * and only when that version is newer than the stored one.
	 *
	 * The snapshot of the form read after the unbinding is not the only way the line could learn
	 * it is empty: that snapshot is skipped while a command holds the lock or when the accounts
	 * cannot be read, and the gateway delivers no command of the state for the unbinding. So the
	 * line is emptied right here, the way a command of the state with no account empties it.
	 *
	 * @param Status $status Status of the pair connector and line.
	 * @param int $gatewayStateVersion Version of the answer of the gateway to the unbinding.
	 *
	 * @return void
	 */
	public function recordGatewayUnbinding(Status $status, int $gatewayStateVersion): void
	{
		$this->recordGatewayAnswer(
			$status,
			$gatewayStateVersion,
			function (Status $status) use ($gatewayStateVersion): void {
				$this->applyConnectionState(
					$status,
					$this->makeConnectionState(self::CONNECTION_STATE_NOT_CONNECTED),
					null,
					$gatewayStateVersion
				);
			}
		);
	}

	/**
	 * @param Status $status Status of the pair connector and line.
	 * @param int $gatewayStateVersion Version of the answer of the gateway.
	 * @param \Closure|null $apply `function (Status $status): void` — the state the answer brings,
	 * applied to the status brought to the storage; `null` when the answer brings the version alone.
	 *
	 * @return void
	 */
	private function recordGatewayAnswer(Status $status, int $gatewayStateVersion, ?\Closure $apply): void
	{
		// the row is compared with what the master holds: a replica lagging behind would never match
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);

		try
		{
			$this->writeState($status, function (Status $status) use ($gatewayStateVersion, $apply): bool {
				$stored = $this->readGatewayStateVersion($status);
				if ($stored !== null && $gatewayStateVersion <= $stored)
				{
					return false;
				}

				$revision = $this->readStateRevision($status);
				if ($apply !== null)
				{
					$apply($status);
				}

				$data = $status->getData();
				$data = is_array($data) ? $data : [];
				$data[self::DATA_GATEWAY_STATE_VERSION] = $gatewayStateVersion;
				$data[self::DATA_STATE_REVISION] = $revision + 1;
				$status->setData($data);

				return true;
			});
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/**
	 * Switches the channel of the line on in the storage at once, through the same conditional
	 * write as the state of the line.
	 *
	 * The switch is the administrator's own action, and the request that makes it goes on to write
	 * the state of the line read from the gateway: `writeState()` brings the status to the row
	 * before every write, so a switch left to the save deferred to the end of the request would be
	 * dropped by it, and that save would find nothing to write. Nor is the status saved as it is:
	 * it carries the state read at the start of the request, possibly older than the one a command
	 * of the gateway has written since. Only the flag is written, over the row as it is now.
	 *
	 * @param Status $status Status of the pair connector and line.
	 *
	 * @return bool Whether the storage holds the channel switched on now.
	 */
	public function writeActivation(Status $status): bool
	{
		// the row is compared with what the master holds: a replica lagging behind would never match
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);

		try
		{
			return $this->writeState($status, static function (Status $status): bool {
				$status->setActive(true);

				return true;
			});
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/**
	 * Writes the state of the line over the row exactly as it was read, and never over a row
	 * another request has changed meanwhile.
	 *
	 * The status is brought to what the storage holds, `$write` decides on it whether the state is
	 * still to be written and changes the status, and the row is updated only while it still holds
	 * the data `$write` has seen. A row changed in between is read again and `$write` is asked
	 * again, so the checks of it, the version above all, always hold for what is written.
	 *
	 * The caller reads off the master: the writers of the state hold its lock, which pins the
	 * connection to the master, and `recordGatewayStateVersion()` pins it itself.
	 *
	 * @param Status $status Status of the pair connector and line.
	 * @param \Closure $write `function (Status $status): bool` — changes the status brought to the
	 * storage, `false` when the state is not to be written over it.
	 *
	 * @return bool Whether the state of `$write` is what the storage holds now.
	 */
	public function writeState(Status $status, \Closure $write): bool
	{
		for ($attempt = 0; $attempt < self::STATE_WRITE_ATTEMPTS; $attempt++)
		{
			$row = $this->readStoredRow((int)$status->getLine());
			if ($row !== null)
			{
				$this->applyStoredRow($status, $row);
			}

			if (!$write($status))
			{
				// the status has been brought to the storage, so the deferred save has nothing to write
				$status->fireUpdateEvent();

				return false;
			}

			if ($row === null)
			{
				// a line with no row of the status has no state a command could be compared with
				$status->save();
				$status->fireUpdateEvent();

				return true;
			}

			$fields = $this->makeStoredFields($status);
			if ($this->isStoredRowEqual($row, $fields))
			{
				// nothing is written, so the cache of the statuses shared by the whole portal stays;
				// the mark of the change is only there when the status of this request lagged behind
				// the row and has just been brought to it, and the deferred save must not write it
				$status->fireUpdateEvent();

				return true;
			}

			if ($this->updateStoredRowIfUnchanged($row, $fields))
			{
				Model\StatusConnectorsTable::cleanCache();
				// clears the mark of the change, so the deferred save has nothing left to write
				$status->fireUpdateEvent();

				return true;
			}
		}

		// overtaken on every attempt: the status still carries the changes of the last attempt, which
		// the storage never took, and the save deferred to the end of the request would write them
		// over the newer row unconditionally; the status is brought back to the storage and its mark
		// of the change is cleared, so that save has nothing to write
		$row = $this->readStoredRow((int)$status->getLine());
		if ($row !== null)
		{
			$this->applyStoredRow($status, $row);
		}
		$status->fireUpdateEvent();

		// the gateway delivers the state of the line anew, newer than all of it
		static::scheduleStateRedelivery((int)$status->getLine());

		return false;
	}

	/**
	 * @return array|null Row of the status as the storage holds it, `DATA` serialized; `null` when there is none.
	 */
	private function readStoredRow(int $lineId): ?array
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();

		$columns = implode(', ', array_map(
			static fn(string $column): string => $helper->quote($column),
			['ID', 'ACTIVE', 'CONNECTION', 'REGISTER', 'ERROR', 'DATA']
		));
		$row = $connection->query(
			'SELECT ' . $columns
			. ' FROM ' . $helper->quote(Model\StatusConnectorsTable::getTableName())
			. ' WHERE ' . $helper->quote('CONNECTOR') . " = '" . $helper->forSql(Library::ID_MAXBUSINESS_CONNECTOR) . "'"
			. ' AND ' . $helper->quote('LINE') . " = '" . $helper->forSql((string)$lineId) . "'"
			. ' ORDER BY ' . $helper->quote('ID') . ' ASC'
			. ' LIMIT 1'
		)->fetch();

		return $row ?: null;
	}

	private function applyStoredRow(Status $status, array $row): void
	{
		$data = is_string($row['DATA']) && $row['DATA'] !== ''
			? unserialize($row['DATA'], ['allowed_classes' => false])
			: null
		;

		$status
			->setActive($row['ACTIVE'] === 'Y')
			->setConnection($row['CONNECTION'] === 'Y')
			->setRegister($row['REGISTER'] === 'Y')
			->setError($row['ERROR'] === 'Y')
			->setData(is_array($data) ? $data : null)
		;
	}

	/**
	 * @return array Columns of the row the status is written to; `DATA` serialized as the storage keeps it.
	 */
	private function makeStoredFields(Status $status): array
	{
		$data = $status->getData();

		return [
			'ACTIVE' => $status->getActive() ? 'Y' : 'N',
			'CONNECTION' => $status->getConnection() ? 'Y' : 'N',
			'REGISTER' => $status->getRegister() ? 'Y' : 'N',
			'ERROR' => $status->getError() ? 'Y' : 'N',
			'DATA' => $data === null ? null : serialize($data),
		];
	}

	/**
	 * An update that changes nothing is counted as no row by the storage, and would be taken for an
	 * update overtaken by another request.
	 */
	private function isStoredRowEqual(array $row, array $fields): bool
	{
		foreach ($fields as $name => $value)
		{
			if (($row[$name] ?? null) !== $value)
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * The conditional update itself: the hash compares the data byte by byte, which a comparison of
	 * text under the collation of the table does not.
	 *
	 * @param array $row Row as it was read.
	 * @param array $fields Columns to write.
	 *
	 * @return bool Whether the row still held what was read and is written now.
	 */
	protected function updateStoredRowIfUnchanged(array $row, array $fields): bool
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();

		$assignments = [];
		foreach ($fields as $name => $value)
		{
			$assignments[] = $helper->quote($name) . ' = ' . ($value === null ? 'NULL' : "'" . $helper->forSql($value) . "'");
		}

		$conditions = [
			is_string($row['DATA'])
				? 'MD5(' . $helper->quote('DATA') . ") = '" . md5($row['DATA']) . "'"
				: $helper->quote('DATA') . ' IS NULL',
		];
		// switching the channel on or off changes the flags alone, and is a change of the row as well
		foreach (['ACTIVE', 'CONNECTION', 'REGISTER', 'ERROR'] as $name)
		{
			$conditions[] = is_string($row[$name] ?? null)
				? $helper->quote($name) . " = '" . $helper->forSql($row[$name]) . "'"
				: $helper->quote($name) . ' IS NULL'
			;
		}

		$connection->queryExecute(
			'UPDATE ' . $helper->quote(Model\StatusConnectorsTable::getTableName())
			. ' SET ' . implode(', ', $assignments)
			. ' WHERE ' . $helper->quote('ID') . ' = ' . (int)$row['ID'] . ' AND ' . implode(' AND ', $conditions)
		);

		return $connection->getAffectedRowsCount() > 0;
	}

	/**
	 * @param Status $status Status of the pair connector and line.
	 *
	 * @return int Revision of the state the status carries; zero for a state never written.
	 */
	public function readStateRevision(Status $status): int
	{
		$data = $status->getData();

		return is_array($data) ? (int)($data[self::DATA_STATE_REVISION] ?? 0) : 0;
	}

	/**
	 * The status of a request is read once and kept for the rest of it: what another request has
	 * written meanwhile is read past it, off the master.
	 *
	 * @return int Revision of the state the storage holds for the line at the moment.
	 */
	public function readStoredStateRevision(int $lineId): int
	{
		$row = Model\StatusConnectorsTable::getList([
			'select' => ['DATA'],
			'filter' => [
				'=CONNECTOR' => Library::ID_MAXBUSINESS_CONNECTOR,
				'=LINE' => $lineId,
			],
			'order' => ['ID' => 'ASC'],
			'limit' => 1,
		])->fetch();

		return is_array($row['DATA'] ?? null) ? (int)($row['DATA'][self::DATA_STATE_REVISION] ?? 0) : 0;
	}

	/**
	 * A gateway of an earlier slice sends no state of the subscription and a later one may send a
	 * value unknown here: neither of them is a reason to warn about anything.
	 */
	private function readB2bSubscriptionState(?array $boundAccount): string
	{
		$state = (string)($boundAccount[self::DATA_B2B_SUBSCRIPTION_STATE] ?? '');

		return in_array($state, self::B2B_SUBSCRIPTION_STATES, true) ? $state : self::B2B_SUBSCRIPTION_NONE;
	}

	/**
	 * Name of the lock the state of the channel of a line is written under: by the command of the
	 * gateway and by the form of the settings alike.
	 */
	public static function makeStateLockName(int $lineId): string
	{
		return 'imconnector_connector_state_' . Library::ID_MAXBUSINESS_CONNECTOR . '_' . $lineId;
	}

	/**
	 * A command of the state that found the lock of the line held has written nothing, and the
	 * gateway does not learn of it unless it waits for the answer. The state of that line is asked
	 * of the gateway a little later, and the gateway delivers anew what it holds for the line, as a
	 * command of its own taken under the lock. One request per line is enough, however many commands
	 * have been refused meanwhile.
	 *
	 * @param int $lineId Line the state of which has not been written.
	 *
	 * @return void
	 */
	public static function scheduleStateRedelivery(int $lineId): void
	{
		\CAgent::AddAgent(
			self::makeStateRedeliveryAgentName($lineId, 1),
			Library::MODULE_ID,
			'N',
			self::STATE_REDELIVERY_DELAY,
			'',
			'Y',
			\ConvertTimeStamp(time() + \CTimeZone::GetOffset() + self::STATE_REDELIVERY_DELAY, 'FULL')
		);

		global $APPLICATION;
		if ($APPLICATION instanceof \CMain)
		{
			$APPLICATION->resetException();
		}
	}

	/**
	 * @internal Runs as the agent registered by `scheduleStateRedelivery()`.
	 *
	 * @param int $lineId Line the state of which is asked of the gateway.
	 * @param int $attempt Number of this request.
	 *
	 * @return string The agent of the next request, empty when there is none to be made.
	 */
	public static function redeliverStateAgent(int $lineId, int $attempt = 1): string
	{
		if ($lineId <= 0 || static::requestStateRedelivery($lineId))
		{
			return '';
		}

		// the reconciliation of the gateway delivers the state of every bound line in the end
		return $attempt < self::STATE_REDELIVERY_ATTEMPTS
			? self::makeStateRedeliveryAgentName($lineId, $attempt + 1)
			: ''
		;
	}

	/**
	 * The gateway is asked for the state of the line alone: it neither reads MAX nor tells the other
	 * lines of the organization, the agents of which ask for themselves.
	 *
	 * The gateway is updated apart from the portals, and one that does not know the command yet
	 * refuses it as not allowed or, older still, answers it with nothing. Such a gateway is asked
	 * for the accounts instead, which make it deliver the state of every line of the organization.
	 *
	 * @param int $lineId Line the state of which is asked of the gateway.
	 *
	 * @return bool Whether the gateway has put the state of the line on its way, or has found the line
	 * holding no account and so no state to deliver.
	 */
	protected static function requestStateRedelivery(int $lineId): bool
	{
		$answer = static::requestConnectorState($lineId);

		if ($answer->isSuccess())
		{
			$payload = $answer->getResult();
			if (is_array($payload) && isset($payload['bound']))
			{
				return true;
			}

			return static::readBusinessAccounts($lineId)->isSuccess();
		}

		foreach ($answer->getErrors() as $error)
		{
			if ($error->getCode() === self::GATEWAY_ERROR_COMMAND_NOT_ALLOWED)
			{
				return static::readBusinessAccounts($lineId)->isSuccess();
			}
		}

		return false;
	}

	/**
	 * @param int $lineId Line the state of which is asked of the gateway.
	 *
	 * @return Result Answer of the gateway: `line` and `bound`, `Y` when the state has been sent to the line.
	 */
	protected static function requestConnectorState(int $lineId): Result
	{
		return (new \Bitrix\ImConnector\Output(Library::ID_MAXBUSINESS_CONNECTOR, $lineId))->requestConnectorState();
	}

	/**
	 * @param int $lineId Line the accounts of the organization of which are read.
	 *
	 * @return Result Answer of the gateway: the organization and its accounts.
	 */
	protected static function readBusinessAccounts(int $lineId): Result
	{
		return (new \Bitrix\ImConnector\Output(Library::ID_MAXBUSINESS_CONNECTOR, $lineId))->getBusinessAccounts();
	}

	private static function makeStateRedeliveryAgentName(int $lineId, int $attempt): string
	{
		return '\\' . self::class . '::redeliverStateAgent(' . $lineId . ', ' . $attempt . ');';
	}

	/**
	 * The state the status of the channel carries at the moment: what the map wrote the last time
	 * it was applied, and an empty string for a channel no state has reached yet.
	 *
	 * @param Status $status Status of the pair connector and line.
	 *
	 * @return string
	 */
	public function readConnectionState(Status $status): string
	{
		$data = $status->getData();

		return is_array($data) ? (string)($data[self::DATA_CONNECTION_STATE] ?? '') : '';
	}

	/**
	 * MAX confirms a business account in four to twenty-four hours, and nobody keeps the form of
	 * the settings open that long: the administrators are told the channel has started working.
	 *
	 * The notification belongs to the transition alone. A repeated delivery of the same event of
	 * MAX writes the same state and moves nothing, so the state the channel had before applying is
	 * what tells a transition from a repeat.
	 *
	 * A channel switched off on the line takes the state of MAX all the same — it has to stay fresh
	 * — but it carries no message of a client, and the administrator who switched it off is told
	 * nothing about it starting. So the working channel is what the notice belongs to, and the check
	 * lives here rather than on the way of the command: every caller passes through it.
	 *
	 * Neither the phone of the account nor any identifier of MAX belongs in the text: the name of
	 * the line and the invitation to open its settings are the whole of it.
	 *
	 * @param string $previousState State of the channel before the state of the gateway was applied.
	 * @param Status $status Status of the pair connector and line, as applying has left it.
	 *
	 * @return void
	 */
	public function notifyActivation(string $previousState, Status $status): void
	{
		if (
			!$status->isStatus()
			|| $previousState === self::CONNECTION_STATE_ACTIVE
			|| $this->readConnectionState($status) !== self::CONNECTION_STATE_ACTIVE
		)
		{
			return;
		}

		$this->deferActivationNotice($status);
	}

	/**
	 * The command of the gateway is answered before the administrators are told anything: the
	 * list of them is read anew on every call and every notification of it is a write of its
	 * own, while the state of the channel is saved by now and nothing of the answer depends on
	 * the notice. The job of the application runs after the response has been sent.
	 *
	 * The seam of the registration is what a case substitutes: a job runs at the end of the
	 * process, and a case would meet it after its own transaction is already rolled back.
	 *
	 * @param Status $status Status of the pair connector and line, as applying has left it.
	 *
	 * @return void
	 */
	protected function deferActivationNotice(Status $status): void
	{
		Application::getInstance()->addBackgroundJob(
			[$this, 'notifyAdministrators'],
			[$status],
			Application::JOB_PRIORITY_LOW
		);
	}

	/**
	 * @internal Runs as the background job registered by `deferActivationNotice()`.
	 *
	 * @param Status $status Status of the pair connector and line, as applying has left it.
	 *
	 * @return void
	 */
	public function notifyAdministrators(Status $status): void
	{
		// the state of the channel is applied whether the notifications of the portal are there or not
		if (!$this->includeNotifyModule())
		{
			return;
		}

		$fields = [
			'NOTIFY_TYPE' => \IM_NOTIFY_SYSTEM,
			'NOTIFY_MODULE' => 'imconnector',
			'NOTIFY_EVENT' => 'admin_notification',
			'NOTIFY_TITLE' => Loc::getMessage('IMCONNECTOR_MAXBUSINESS_ACTIVATED_NOTIFY_TITLE'),
			'NOTIFY_MESSAGE' => Loc::getMessage('IMCONNECTOR_MAXBUSINESS_ACTIVATED_NOTIFY_MESSAGE', [
				'#LINE_NAME#' => (string)($status->getLineConfig()['LINE_NAME'] ?? ''),
			]),
		];

		foreach ($this->getAdminIds() as $adminId)
		{
			$this->sendNotification(['TO_USER_ID' => $adminId] + $fields);
		}
	}

	protected function includeNotifyModule(): bool
	{
		return Loader::includeModule('im');
	}

	protected function sendNotification(array $fields): void
	{
		\CIMNotify::Add($fields);
	}

	/**
	 * @return array Administrators of the portal, the box and the cloud alike.
	 */
	protected function getAdminIds(): array
	{
		if (Loader::includeModule('bitrix24'))
		{
			return \CBitrix24::getAllAdminId();
		}

		$adminIds = [];
		$groupUsers = \CGroup::GetGroupUserEx(1);
		while ($row = $groupUsers->fetch())
		{
			$adminIds[] = (int)$row['USER_ID'];
		}

		return $adminIds;
	}

	private function makeConnectionState(string $state, ?string $errorCode = null): array
	{
		return [
			self::DATA_CONNECTION_STATE => $state,
			self::DATA_ERROR_CODE => $errorCode,
		];
	}

	private function readCallErrorCode(Result $answer): string
	{
		foreach ($answer->getErrors() as $error)
		{
			$code = (string)$error->getCode();
			if ($code !== '')
			{
				return $code;
			}
		}

		return self::ERROR_STATE_NOT_RESOLVED;
	}
}
