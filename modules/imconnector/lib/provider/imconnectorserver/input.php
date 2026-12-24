<?php
namespace Bitrix\ImConnector\Provider\ImConnectorServer;

use Bitrix\ImConnector\Connector;
use Bitrix\ImConnector\Connectors;
use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Text\Encoding;

use Bitrix\ImConnector\DeliveryMark;
use Bitrix\ImConnector\Error;
use Bitrix\ImConnector\InfoConnectors;
use Bitrix\ImConnector\Library;
use Bitrix\ImConnector\Result;
use Bitrix\ImConnector\Status;
use Bitrix\ImConnector\Converter;
use Bitrix\ImConnector\Provider\Base;

class Input extends Base\Input
{
	/**
	 * Command of this provider alone. The state of a channel of MAX for business follows the
	 * notifications of an external platform, so the gateway tells the portal about it instead of
	 * waiting to be asked.
	 */
	private const COMMAND_CONNECTOR_STATE = 'receivingConnectorState';

	/** Seconds the block of reading, applying and telling the administrators waits for its lock. */
	private const LOCK_CONNECTOR_STATE_TIMEOUT = 3;

	/** Refusal of a command whose state is not written because another request holds the lock of it. */
	public const ERROR_CONNECTOR_STATE_LOCKED = 'CONNECTOR_STATE_LOCKED';

	protected $type = '';

	/** @var \Bitrix\Main\Error[] Errors of the messages of the current command the line has not written. */
	private array $unwrittenMessageErrors = [];

	/**
	 * @param array $params
	 */
	public function __construct(array $params)
	{
		parent::__construct($params);

		$resultAuthorize = $this->authorize($params);

		if ($resultAuthorize->isSuccess())
		{
			$params['DATA'] = unserialize(base64_decode($params['DATA']), ['allowed_classes' => false]);
			$params = Converter::convertEmptyInStub($params);
			if (!is_array($params['DATA']))
			{
				$params['DATA'] = [];
			}

			$this->params = $params;
			$this->type = $params['BX_TYPE'];
			$this->command = $this->params['BX_COMMAND'];
			$this->connector = $this->params['CONNECTOR'];
			$this->line = $this->params['LINE'];
			$this->data = $this->params['DATA'];
		}
		else
		{
			$this->result->addErrors($resultAuthorize->getErrors());
		}
	}

	/**
	 * Authorization of the server on the client.
	 *
	 * @param $params
	 * @return Result
	 */
	private function authorize($params): Result
	{
		$result = new Result();

		if (!isset($params['BX_HASH']) || empty($params['BX_HASH']))
		{
			$result->addError(new Error('Hash is empty', 'HASH_EMPTY', __METHOD__));
		}
		else
		{
			$hash = $params['BX_HASH'];
			unset($params['BX_HASH']);

			if ($params['BX_TYPE'] === self::TYPE_BITRIX24)
			{
				if ($this->requestSign($params['BX_TYPE'], md5(implode('|', $params) . '|' . \BX24_HOST_NAME)) === $hash)
				{
					return $result;//ok
				}
			}
			elseif ($params['BX_TYPE'] === self::TYPE_CP)
			{
				if ($this->requestSign($params['BX_TYPE'], md5(implode('|', $params))) === $hash)
				{
					return $result;//ok
				}
			}

			$result->addError(new Error('Licence key is invalid', 'LICENCE_ERROR', __METHOD__));
		}

		return $result;
	}

	/**
	 * The method requests a hash of a license key.
	 *
	 * @param $type
	 * @param $str
	 * @return string
	 */
	private function requestSign($type, $str): string
	{
		if (
			$type == self::TYPE_BITRIX24
			&& function_exists('bx_sign')
		)
		{
			$result = (string)\bx_sign($str);
		}
		else
		{
			$LICENSE_KEY = '';
			include($_SERVER['DOCUMENT_ROOT'] . '/bitrix/license_key.php');
			$result = md5($str. md5($LICENSE_KEY));
		}

		return $result;
	}

	/**
	 * The shared routing of the module serves every connector of it, and a command of one connector
	 * is no business of it: the rest of them go to the parent untouched.
	 *
	 * A connector the portal does not keep active is refused here as it is for every other command
	 * of the module: the parent is what names the refusal, and this command is served past it.
	 *
	 * @param $command
	 * @param $connector
	 * @param null $line
	 * @param array $data
	 * @return Result
	 */
	public function routing($command, $connector, $line = null, $data = []): Result
	{
		if (
			$command === self::COMMAND_CONNECTOR_STATE
			&& !empty($connector)
			&& Connector::isConnector($connector)
		)
		{
			return $this->receivingConnectorState();
		}

		return parent::routing($command, $connector, $line, $data);
	}

	/**
	 * The state of the channel the gateway reports the snapshot of.
	 *
	 * The command carries no state of the channel: the map of it lives in the connector handler of
	 * the portal, and resolving it a second time on the side of the gateway would give two
	 * implementations of one map. So the snapshot and the state of the organization are resolved
	 * here and only then written.
	 *
	 * Reading the state, applying it and telling the administrators is one block: MAX repeats the
	 * same event, and two commands of it served at once would each see the state of the other as
	 * unwritten. The lock of the pair of the connector and the line is what keeps them apart.
	 *
	 * A command that has not got the lock writes nothing: the form of the settings writes the state
	 * under the same lock and checks the revision of it only before it saves, so a state written
	 * past the lock would be overwritten with an older one. The refusal is a temporary one, and the
	 * state is asked of the gateway anew.
	 *
	 * @return Result
	 */
	protected function receivingConnectorState(): Result
	{
		$result = clone $this->result;

		if (!$result->isSuccess())
		{
			return $result;
		}

		if ($this->connector !== Library::ID_MAXBUSINESS_CONNECTOR)
		{
			return $result->addError(new Error(
				Loc::getMessage('IMCONNECTOR_NOT_SPECIFIED_CORRECT_CONNECTOR'),
				Library::ERROR_IMCONNECTOR_NOT_SPECIFIED_CORRECT_CONNECTOR,
				__METHOD__,
				[
					'$command' => $this->command,
					'$connector' => $this->connector,
					'$line' => $this->line,
				]
			));
		}

		$lockName = Connectors\MaxBusiness::makeStateLockName((int)$this->line);
		if (!$this->lockConnectorState($lockName))
		{
			$this->requestConnectorStateAgain();

			return $result->addError(new Error(
				'The state of the channel is being written by another request',
				self::ERROR_CONNECTOR_STATE_LOCKED,
				__METHOD__,
				[
					'$connector' => $this->connector,
					'$line' => $this->line,
				]
			));
		}

		try
		{
			$this->applyConnectorState();
		}
		finally
		{
			$this->unlockConnectorState($lockName);
		}

		return $result;
	}

	/**
	 * The gateway does not wait for the answer to this command unless it is the one an event of MAX
	 * depends on, so the refusal alone reaches nobody. The state is asked of the gateway once more,
	 * and it comes back as a command of its own.
	 *
	 * @return void
	 */
	protected function requestConnectorStateAgain(): void
	{
		Connectors\MaxBusiness::scheduleStateRedelivery((int)$this->line);
	}

	/**
	 * @return void
	 */
	private function applyConnectorState(): void
	{
		/** @var Connectors\MaxBusiness $connectorHandler the connector of the command is checked above */
		$connectorHandler = Connector::initConnectorHandler($this->connector);

		// the form prints this snapshot as it is, and the command is the second way it reaches the
		// data of the status: the boundary of the portal owns the encoding on both ways in
		$account = is_array($this->data['account'] ?? null)
			? $connectorHandler->escapeAccount($this->data['account'])
			: null
		;
		$organizationState = (string)($this->data['organizationState'] ?? '');

		// the answer of the gateway the map is resolved against: the command that arrived is itself
		// the successful read, and it brings the snapshot instead of a payload to be parsed
		$delivered = new Result();
		$delivered->setResult([]);

		$status = Status::getInstance($this->connector, (int)$this->line);
		$gatewayStateVersion = Connectors\MaxBusiness::parseGatewayStateVersion($this->data);
		$connectionState = $connectorHandler->resolveConnectionState($delivered, $organizationState, $account);

		$stateBefore = '';
		$workingBefore = false;
		$statusBefore = [];

		// the state is written over the row exactly as it was checked: the version of a binding or
		// an unbinding is written past the lock, and a row it has changed is checked anew
		$written = $connectorHandler->writeState(
			$status,
			function (Status $status) use (
				$connectorHandler,
				$gatewayStateVersion,
				$connectionState,
				$account,
				&$stateBefore,
				&$workingBefore,
				&$statusBefore
			): bool {
				// a snapshot the queue of the gateway took before a binding or an unbinding of the line
				// and delivered after it is older than the state written since and is dropped; a command
				// without a version comes from a gateway of an earlier slice, see
				// MaxBusiness::parseGatewayStateVersion()
				if ($connectorHandler->isGatewayStateOutdated($status, $gatewayStateVersion))
				{
					return false;
				}

				// the transition of the channel is visible here and nowhere else: the state the
				// command writes is the same one a repeat of the event of MAX writes again
				$stateBefore = $connectorHandler->readConnectionState($status);
				$workingBefore = $status->isStatus();
				$statusBefore = $this->snapshotStatus($status);

				$connectorHandler->applyConnectionState($status, $connectionState, $account, $gatewayStateVersion);

				return true;
			}
		);
		if (!$written)
		{
			return;
		}

		// the form of the settings and the read-model of the line both keep the state they were
		// built with, and nobody is going to reopen the form to refresh them; the reconciliation
		// repeats the state of every bound line, and a repeat leaves both caches as they are
		if ($statusBefore !== $this->snapshotStatus($status))
		{
			Connector::cleanCacheConnector(
				$this->line,
				Connector::getCacheIdConnector($this->line, $this->connector)
			);
		}

		if ($workingBefore !== $status->isStatus())
		{
			$this->refreshLineInfo();
		}

		$connectorHandler->notifyActivation($stateBefore, $status);
	}

	/**
	 * @return array What the status of the pair connector and line holds, to tell a change from a repeat.
	 */
	private function snapshotStatus(Status $status): array
	{
		// the version alone moves with every command and is no change either cache would show
		$data = $status->getData();
		if (is_array($data))
		{
			unset($data[Connectors\MaxBusiness::DATA_GATEWAY_STATE_VERSION]);
		}

		return [
			$status->getId(),
			$status->getActive(),
			$status->getConnection(),
			$status->getRegister(),
			$status->getError(),
			serialize($data),
		];
	}

	/**
	 * MAX repeats a notification five times over some ninety seconds, the first repeats coming after
	 * one and two, and the fingerprint of the event guards the gateway only once the previous
	 * delivery is written. So two commands of one event can be served at once, read the state of the
	 * channel before either has saved it, and tell every administrator of the portal the same thing
	 * twice. The block of reading, applying and telling is serialized per pair of connector and line
	 * instead.
	 *
	 * A command that has not got the lock writes no state: see `receivingConnectorState()`.
	 *
	 * `Connection::lock()` turns the master on around its own `GET_LOCK` alone, so the section that
	 * reads the state is pinned to the master as well: a state read off a lagging replica would
	 * defeat the lock it is taken under.
	 *
	 * @param string $lockName Name of the lock of the pair connector and line.
	 *
	 * @return bool Whether the lock is held by this call.
	 */
	protected function lockConnectorState(string $lockName): bool
	{
		if (!Application::getConnection()->lock($lockName, self::LOCK_CONNECTOR_STATE_TIMEOUT))
		{
			return false;
		}

		Application::getInstance()->getConnectionPool()->useMasterOnly(true);

		return true;
	}

	/**
	 * @param string $lockName Name of the lock of the pair connector and line.
	 *
	 * @return void
	 */
	protected function unlockConnectorState(string $lockName): void
	{
		try
		{
			Application::getConnection()->unlock($lockName);
		}
		finally
		{
			Application::getInstance()->getConnectionPool()->useMasterOnly(false);
		}
	}

	/**
	 * Contact Center and the rest of the consumers of the line read the channel out of the
	 * read-model and not out of the status of it, and nobody is going to open the form of the
	 * settings to have it rebuilt.
	 *
	 * @return void
	 */
	protected function refreshLineInfo(): void
	{
		InfoConnectors::refreshInfoConnectors((int)$this->line);
	}

	/**
	 * The gateway reads no result of a single message, only whether the answer failed. MAX for
	 * business repeats an event until it is answered, and the gateway sends its messages one per
	 * request, so a message of it the line has not written fails the whole answer with the reasons
	 * of that message.
	 *
	 * @return Result
	 */
	protected function receivingMessage(): Result
	{
		$this->unwrittenMessageErrors = [];

		$result = parent::receivingMessage();

		// The per-message result is dropped for everybody else: nobody on the other side reads it, while it
		// is the bulk of the answer and it repeats the messages just delivered. Connectors that do read it
		// keep it — for them a message the open line refused is the difference between a delivery to report
		// and one to ask for again (@see Library::ENABLE_RECEIVING_MESSAGE_RESULT).
		if (!in_array($this->connector, Library::ENABLE_RECEIVING_MESSAGE_RESULT, true))
		{
			$result->setData([]);
		}

		foreach ($this->unwrittenMessageErrors as $error)
		{
			$result->addError(new Error($error->getMessage(), $error->getCode(), __METHOD__));
		}
		$this->unwrittenMessageErrors = [];

		return $result;
	}

	/**
	 * @param $message
	 * @return Result
	 */
	protected function processingMessage($message): Result
	{
		$result = parent::processingMessage($message);

		if (!$result->isSuccess() && $this->connector === Library::ID_MAXBUSINESS_CONNECTOR)
		{
			array_push($this->unwrittenMessageErrors, ...$result->getErrors());
		}

		return $result;
	}

	/**
	 * @return Result
	 */
	protected function receivingStatusDelivery(): Result
	{
		$result = parent::receivingStatusDelivery();

		if ($result->isSuccess())
		{
			$connectorHandler = Connector::initConnectorHandler($this->connector);
			foreach ($this->data as $messageData)
			{
				$connectorHandler->removeMessageDeliveryMark(
					(int)$messageData['im']['message_id'],
					(int)$messageData['im']['chat_id']
				);
			}
		}

		return $result;
	}
}
