<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage vote
 * @copyright 2001-2016 Bitrix
 */
namespace Bitrix\Vote;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\SqlExpression;
use \Bitrix\Main\Entity;
use \Bitrix\Main\Error;
use Bitrix\Main\ORM\Data\AddResult;
use Bitrix\Main\ORM\Event;
use \Bitrix\Main\Result;
use \Bitrix\Main\Type\DateTime;
use \Bitrix\Vote\Base\BaseObject;
use \Bitrix\Vote\Vote;

/**
 * Class VoteEventTable
 * Fields:
 * <ul>
 * <li> ID int mandatory
 * <li> COOKIE_ID int,
 * <li> AUTH_USER_ID int,
 * <li> COUNTER int,
 * <li> DATE_FIRST datetime,
 * <li> DATE_LAST datetime,
 * <li> LAST_IP string(15),
 * <li> STAT_GUEST_ID int,
 * </ul>
 *
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_User_Query query()
 * @method static EO_User_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_User_Result getById($id)
 * @method static EO_User_Result getList(array $parameters = [])
 * @method static EO_User_Entity getEntity()
 * @method static \Bitrix\Vote\EO_User createObject($setDefaultValues = true)
 * @method static \Bitrix\Vote\EO_User_Collection createCollection()
 * @method static \Bitrix\Vote\EO_User wakeUpObject($row)
 * @method static \Bitrix\Vote\EO_User_Collection wakeUpCollection($rows)
 */
class UserTable extends Entity\DataManager
{
	/**
	 * Returns DB table name for entity
	 *
	 * @return string
	 */
	public static function getTableName()
	{
		return 'b_vote_user';
	}

	/**
	 * Returns entity map definition.
	 *
	 * @return array
	 */
	public static function getMap()
	{
		return array(
			'ID' => array(
				'data_type' => 'integer',
				'primary' => true,
				'autocomplete' => true,
			),
			'COOKIE_ID' => array(
				'data_type' => 'integer',
			),
			'AUTH_USER_ID' => array(
				'data_type' => 'integer',
			),
			'COUNTER' => array(
				'data_type' => 'integer',
			),
			'DATE_FIRST' => array(
				'data_type' => 'datetime',
			),
			'DATE_LAST' => array(
				'data_type' => 'datetime',
			),
			'LAST_IP' => array(
				'data_type' => 'string',
				'size' => 15,
			),
			'STAT_GUEST_ID' => array(
				'data_type' => 'integer',
			),
			'USER' => array(
				'data_type' => '\Bitrix\Main\UserTable',
				'reference' => array(
					'=this.AUTH_USER_ID' => 'ref.ID',
				),
				'join_type' => 'LEFT',
			),
		);
	}
	/**
	 * @param array $id User IDs.
	 * @param mixed $increment True - increment, false - decrement, integer - exact value.
	 * @return void
	 */
	public static function setCounter(array $id, $increment = true)
	{
		if (empty($id))
			return;

		$connection = \Bitrix\Main\Application::getInstance()->getConnection();

		$sql = intval($increment);
		if ($increment === true)
			$sql = "COUNTER+1";
		else if ($increment === false)
			$sql = "COUNTER-1";
		$connection->queryExecute("UPDATE ".self::getTableName()." SET COUNTER=".$sql." WHERE ID IN (".implode(", ", $id).")");
	}
}

class User extends BaseObject
{
	private const DB_TIMELOCK = 15;
	const SYSTEM_USER_ID = 0;
	static $usersIds = [];

	static $instance = null;

	/**
	 * @return void
	 * @throws ArgumentException
	 */
	public function init()
	{
/*		if ($this->id != $this->getUser()->getId())
			throw new ArgumentException("User id is wrong.");*/
	}

	/**
	 * @return int
	 */
	public function getCookieId()
	{
		global $APPLICATION;
		return intval($APPLICATION->get_cookie("VOTE_USER_ID"));
	}
	/**
	 * @return int
	 */
	public function getVotedUserId()
	{
		$cookieId = self::getCookieId();
		$filter = [
			"COOKIE_ID" => $cookieId,
			"AUTH_USER_ID"	=> intval($this->getId())
		];
		$id = implode("_", $filter);

		if ($cookieId > 0 && !array_key_exists($id, self::$usersIds) && ($res = UserTable::getList([
				"select" => ["ID"],
				"filter" => [
					"COOKIE_ID" => $cookieId,
					"AUTH_USER_ID"	=> intval($this->getId())
				]
			])->fetch()))
		{
			self::$usersIds[$id] = intval($res["ID"]);
		}
		return isset(self::$usersIds[$id]) ? self::$usersIds[$id] : 0;
	}

	/**
	 * @return void
	 */
	public function setCookieId($id)
	{
		$cookie = new \Bitrix\Main\Web\Cookie("VOTE_USER_ID", strval($id));
		\Bitrix\Main\Context::getCurrent()->getResponse()->addCookie($cookie);
	}
	/**
	 * @param null $incrementCount If true - increment, in false - decrement, null - no changes.
	 * @return int
	 */
	public function setVotedUserId($incrementCount = null)
	{
		$id = $this->getVotedUserId();
		$fields = array(
			"STAT_GUEST_ID"	=> intval($_SESSION["SESS_GUEST_ID"] ?? 0),
			"DATE_LAST"		=> new DateTime(),
			"LAST_IP"		=> $_SERVER["REMOTE_ADDR"]
		);
		if ($incrementCount === true)
			$fields["COUNTER"] = new SqlExpression('?# + 1', 'COUNTER');
		else if ($incrementCount === false)
			$fields["COUNTER"] = new SqlExpression('?# - 1', 'COUNTER');

		if ($id > 0)
		{
			$dbRes = UserTable::update($id, $fields);
			$dbRes->setData(["COOKIE_ID" => $this->getCookieId()]);
		}
		else
		{
			$add = true;
			$fields = [
					"AUTH_USER_ID"	=> intval($this->getId()),
					"DATE_FIRST"	=> new DateTime(),
					"COUNTER" => ($incrementCount === true ? 1 : 0)
				] + $fields;
			if ($this->getCookieId() > 0)
			{
				$dbRes = UserTable::add(["COOKIE_ID" => $this->getCookieId()] + $fields);
				$add = !$dbRes->isSuccess();
			}
			if ($add)
			{
				$connection = \Bitrix\Main\Application::getInstance()->getConnection();
				$insert = $connection->getSqlHelper()->prepareInsert(UserTable::getTableName(), $fields);
				$sql = "INSERT INTO ".UserTable::getTableName()."(COOKIE_ID, ".$insert[0].") ".
					"SELECT COALESCE(MAX(COOKIE_ID) + 1, 0), ".$insert[1] . " FROM ".UserTable::getTableName();
				$connection->queryExecute($sql);
				$dbRes = new AddResult();
				$dbRes->setId($connection->getInsertedId());
				$dbRes->setData(UserTable::getById($dbRes->getId())->fetch());
			}
		}
		$id = $dbRes->getId();
		$fields = $dbRes->getData();
		self::$usersIds[implode(
			"_",
			[
				"COOKIE_ID" => $fields["COOKIE_ID"],
				"AUTH_USER_ID"	=> $fields["AUTH_USER_ID"] ?? null
			]
		)] = $id;
		self::setCookieId($fields["COOKIE_ID"]);
		return $id;
	}

	/** @internal The voter row the browser of the user already has, found by its cookie. */
	public function findVoterIdentity(): ?array
	{
		$id = $this->getVotedUserId();
		if ($id > 0)
		{
			$row = UserTable::getByPrimary($id)->fetch();
			if ($row !== false)
			{
				return $row;
			}
		}

		return null;
	}

	/** @internal Resolves the real identity needed by legacy callbacks without recording a vote. */
	public function resolveVoterIdentity(): array
	{
		return $this->findVoterIdentity() ?? $this->addVoterIdentity();
	}

	/** @internal Adds the voter row for a browser that has none; findVoterIdentity() has been asked before. */
	public function addVoterIdentity(): array
	{
		$now = new DateTime();
		$fields = [
			'AUTH_USER_ID' => (int)$this->getId(),
			'COUNTER' => 0,
			'DATE_FIRST' => $now,
			'DATE_LAST' => $now,
		];
		if ($this->getCookieId() > 0)
		{
			$added = UserTable::add(['COOKIE_ID' => $this->getCookieId()] + $fields);
			if ($added->isSuccess())
			{
				return self::fetchVoterIdentity((int)$added->getId());
			}
		}
		$connection = Application::getConnection();
		$insert = $connection->getSqlHelper()->prepareInsert(UserTable::getTableName(), $fields);
		$connection->queryExecute(
			'INSERT INTO ' . UserTable::getTableName() . '(COOKIE_ID, ' . $insert[0] . ') '
			. 'SELECT COALESCE(MAX(COOKIE_ID) + 1, 0), ' . $insert[1] . ' FROM ' . UserTable::getTableName(),
		);

		return self::fetchVoterIdentity((int)$connection->getInsertedId());
	}

	/** A row deleted right after its insert, or an unknown inserted ID, is refused as a failed write. */
	private static function fetchVoterIdentity(int $id): array
	{
		$row = $id > 0 ? UserTable::getByPrimary($id)->fetch() : false;
		if ($row === false)
		{
			throw new \Bitrix\Main\SystemException('The voter identity is not found');
		}

		return $row;
	}

	/** @internal Publishes identity only after the ballot has committed. */
	public function publishVoterIdentity(array $identity): void
	{
		self::$usersIds[$identity['COOKIE_ID'] . '_' . (int)$this->getId()] = (int)$identity['ID'];
		$this->setCookieId($identity['COOKIE_ID']);
	}

	/**
	 * @param integer $voteId Vote ID.
	 * @return bool|int
	 */
	public function isVotedFor($voteId)
	{
		$result = false;
		if ($voteId > 0)
		{
			/** @var Vote $vote */
			$vote = Vote::loadFromId($voteId);
			$result = $vote->isVotedFor($this);
		}
		return $result;
	}
	/**
	 * @param integer $voteId Vote ID.
	 * @param integer $userId User ID.
	 * @return bool|int
	 */
	public static function isUserVotedFor($voteId, $userId)
	{
		$result = false;
		if ($voteId > 0)
		{
			/** @var Vote $vote */
			$vote = Vote::loadFromId($voteId);
			$result = $vote->isVotedFor($userId);
		}
		return $result;
	}

	protected function getLockingKey(int $voteId): string
	{
		return implode('_', [
			static::class,
			$this->getId() > 0 ? $this->getId() : bitrix_sessid(),
			$voteId
		]);
	}

	public function lock(int $voteId): bool
	{
		$lockingKey = $this->getLockingKey($voteId);
		return Application::getConnection()->lock($lockingKey, self::DB_TIMELOCK);
	}

	/** @internal Checks the current session without acquiring another lock. */
	public function ownsLock(int $voteId): bool
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$connection = Application::getConnection();
			$key = $this->getLockingKey($voteId);
			$unique = \CMain::GetServerUniqID();
			if ($connection instanceof \Bitrix\Main\DB\MysqlCommonConnection)
			{
				$name = $connection->getSqlHelper()->forSql(md5($unique) . md5($key));
				$row = $connection->query(
					"SELECT IS_USED_LOCK('" . $name . "') AS OWNER_ID, CONNECTION_ID() AS CONNECTION_ID",
				)->fetch();

				return $row['OWNER_ID'] !== null && (string)$row['OWNER_ID'] === (string)$row['CONNECTION_ID'];
			}
			if ($connection instanceof \Bitrix\Main\DB\PgsqlConnection)
			{
				$name = crc32($unique . '|' . $key);

				return (bool)$connection->queryScalar(
					"SELECT 1 FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()"
					. ' AND granted AND classid = 0 AND objid = ' . $name . ' AND objsubid = 1',
				);
			}

			return false;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function unlock(int $voteId)
	{
		$lockingKey = $this->getLockingKey($voteId);
		Application::getConnection()->unlock($lockingKey);
	}

	/**
	 * @return User
	 */
	public static function getCurrent()
	{
		global $USER;
		if (is_null(self::$instance))
			self::$instance = self::loadFromId($USER->getId());
		return self::$instance;
	}

	public static function onUserLogin()
	{
		$_SESSION["VOTE"] = ["VOTES" => []];
	}
}