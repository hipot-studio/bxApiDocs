<?php

/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\OfficeEmployeeTable:stafftrack/lib/Internal/Model/OfficeEmployeeTable.php */
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * OfficeEmployee
	 * @see \Bitrix\StaffTrack\Internal\Model\OfficeEmployeeTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getOfficeId()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee setOfficeId(\int|\Bitrix\Main\DB\SqlExpression $officeId)
	 * @method bool hasOfficeId()
	 * @method bool isOfficeIdFilled()
	 * @method bool isOfficeIdChanged()
	 * @method \int remindActualOfficeId()
	 * @method \int requireOfficeId()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee resetOfficeId()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee unsetOfficeId()
	 * @method \int fillOfficeId()
	 * @method \int getUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee setUserId(\int|\Bitrix\Main\DB\SqlExpression $userId)
	 * @method bool hasUserId()
	 * @method bool isUserIdFilled()
	 * @method bool isUserIdChanged()
	 * @method \int remindActualUserId()
	 * @method \int requireUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee resetUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee unsetUserId()
	 * @method \int fillUserId()
	 * @method \int getCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee setCreatedBy(\int|\Bitrix\Main\DB\SqlExpression $createdBy)
	 * @method bool hasCreatedBy()
	 * @method bool isCreatedByFilled()
	 * @method bool isCreatedByChanged()
	 * @method \int remindActualCreatedBy()
	 * @method \int requireCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee resetCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee unsetCreatedBy()
	 * @method \int fillCreatedBy()
	 * @method \Bitrix\Main\Type\DateTime getDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee setDateCreate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateCreate)
	 * @method bool hasDateCreate()
	 * @method bool isDateCreateFilled()
	 * @method bool isDateCreateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateCreate()
	 * @method \Bitrix\Main\Type\DateTime requireDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee resetDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee unsetDateCreate()
	 * @method \Bitrix\Main\Type\DateTime fillDateCreate()
	 * @method \Bitrix\Main\EO_User getUser()
	 * @method \Bitrix\Main\EO_User remindActualUser()
	 * @method \Bitrix\Main\EO_User requireUser()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee setUser(\Bitrix\Main\EO_User $object)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee resetUser()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee unsetUser()
	 * @method bool hasUser()
	 * @method bool isUserFilled()
	 * @method bool isUserChanged()
	 * @method \Bitrix\Main\EO_User fillUser()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\OfficeEmployee wakeUp($data)
	 */
	class EO_OfficeEmployee extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\OfficeEmployeeTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\OfficeEmployeeTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * OfficeEmployeeCollection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getOfficeIdList()
	 * @method \int[] fillOfficeId()
	 * @method \int[] getUserIdList()
	 * @method \int[] fillUserId()
	 * @method \int[] getCreatedByList()
	 * @method \int[] fillCreatedBy()
	 * @method \Bitrix\Main\Type\DateTime[] getDateCreateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateCreate()
	 * @method \Bitrix\Main\EO_User[] getUserList()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployeeCollection getUserCollection()
	 * @method \Bitrix\Main\EO_User_Collection fillUser()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\OfficeEmployee $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\OfficeEmployee $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\OfficeEmployee $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\OfficeEmployeeCollection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployeeCollection merge(?\Bitrix\StaffTrack\Internal\Model\OfficeEmployeeCollection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployeeCollection filter(callable $callback)
	 */
	class EO_OfficeEmployee_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\OfficeEmployeeTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\OfficeEmployeeTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_OfficeEmployee_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployeeCollection fetchCollection()
	 */
	class EO_OfficeEmployee_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployeeCollection fetchCollection()
	 */
	class EO_OfficeEmployee_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployeeCollection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployee wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeEmployeeCollection wakeUpCollection($rows)
	 */
	class EO_OfficeEmployee_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\AddressQueueTable:stafftrack/lib/Internal/Model/AddressQueueTable.php */
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * EO_AddressQueue
	 * @see \Bitrix\StaffTrack\Internal\Model\AddressQueueTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getCheckInId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue setCheckInId(\int|\Bitrix\Main\DB\SqlExpression $checkInId)
	 * @method bool hasCheckInId()
	 * @method bool isCheckInIdFilled()
	 * @method bool isCheckInIdChanged()
	 * @method \int getViewerId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue setViewerId(\int|\Bitrix\Main\DB\SqlExpression $viewerId)
	 * @method bool hasViewerId()
	 * @method bool isViewerIdFilled()
	 * @method bool isViewerIdChanged()
	 * @method \int getUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue setUserId(\int|\Bitrix\Main\DB\SqlExpression $userId)
	 * @method bool hasUserId()
	 * @method bool isUserIdFilled()
	 * @method bool isUserIdChanged()
	 * @method \int remindActualUserId()
	 * @method \int requireUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue resetUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue unsetUserId()
	 * @method \int fillUserId()
	 * @method \Bitrix\Main\Type\DateTime getPointDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue setPointDate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $pointDate)
	 * @method bool hasPointDate()
	 * @method bool isPointDateFilled()
	 * @method bool isPointDateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualPointDate()
	 * @method \Bitrix\Main\Type\DateTime requirePointDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue resetPointDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue unsetPointDate()
	 * @method \Bitrix\Main\Type\DateTime fillPointDate()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue wakeUp($data)
	 */
	class EO_AddressQueue extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\AddressQueueTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\AddressQueueTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * EO_AddressQueue_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getCheckInIdList()
	 * @method \int[] getViewerIdList()
	 * @method \int[] getUserIdList()
	 * @method \int[] fillUserId()
	 * @method \Bitrix\Main\Type\DateTime[] getPointDateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillPointDate()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\EO_AddressQueue $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\EO_AddressQueue $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\EO_AddressQueue $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue_Collection merge(?\Bitrix\StaffTrack\Internal\Model\EO_AddressQueue_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue_Collection filter(callable $callback)
	 */
	class EO_AddressQueue_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\AddressQueueTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\AddressQueueTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_AddressQueue_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue_Collection fetchCollection()
	 */
	class EO_AddressQueue_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue_Collection fetchCollection()
	 */
	class EO_AddressQueue_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_AddressQueue_Collection wakeUpCollection($rows)
	 */
	class EO_AddressQueue_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\CheckInTable:stafftrack/lib/Internal/Model/CheckInTable.php */
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * CheckIn
	 * @see \Bitrix\StaffTrack\Internal\Model\CheckInTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn setUserId(\int|\Bitrix\Main\DB\SqlExpression $userId)
	 * @method bool hasUserId()
	 * @method bool isUserIdFilled()
	 * @method bool isUserIdChanged()
	 * @method \int remindActualUserId()
	 * @method \int requireUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn resetUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn unsetUserId()
	 * @method \int fillUserId()
	 * @method \Bitrix\Main\Type\DateTime getDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn setDateCreate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateCreate)
	 * @method bool hasDateCreate()
	 * @method bool isDateCreateFilled()
	 * @method bool isDateCreateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateCreate()
	 * @method \Bitrix\Main\Type\DateTime requireDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn resetDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn unsetDateCreate()
	 * @method \Bitrix\Main\Type\DateTime fillDateCreate()
	 * @method \int getEntityType()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn setEntityType(\int|\Bitrix\Main\DB\SqlExpression $entityType)
	 * @method bool hasEntityType()
	 * @method bool isEntityTypeFilled()
	 * @method bool isEntityTypeChanged()
	 * @method \int remindActualEntityType()
	 * @method \int requireEntityType()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn resetEntityType()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn unsetEntityType()
	 * @method \int fillEntityType()
	 * @method null|\string getLatitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn setLatitude(null|\string|\Bitrix\Main\DB\SqlExpression $latitude)
	 * @method bool hasLatitude()
	 * @method bool isLatitudeFilled()
	 * @method bool isLatitudeChanged()
	 * @method null|\string remindActualLatitude()
	 * @method null|\string requireLatitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn resetLatitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn unsetLatitude()
	 * @method null|\string fillLatitude()
	 * @method null|\string getLongitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn setLongitude(null|\string|\Bitrix\Main\DB\SqlExpression $longitude)
	 * @method bool hasLongitude()
	 * @method bool isLongitudeFilled()
	 * @method bool isLongitudeChanged()
	 * @method null|\string remindActualLongitude()
	 * @method null|\string requireLongitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn resetLongitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn unsetLongitude()
	 * @method null|\string fillLongitude()
	 * @method null|\string getDescription()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn setDescription(null|\string|\Bitrix\Main\DB\SqlExpression $description)
	 * @method bool hasDescription()
	 * @method bool isDescriptionFilled()
	 * @method bool isDescriptionChanged()
	 * @method null|\string remindActualDescription()
	 * @method null|\string requireDescription()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn resetDescription()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn unsetDescription()
	 * @method null|\string fillDescription()
	 * @method null|\string getAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn setAddress(null|\string|\Bitrix\Main\DB\SqlExpression $address)
	 * @method bool hasAddress()
	 * @method bool isAddressFilled()
	 * @method bool isAddressChanged()
	 * @method null|\string remindActualAddress()
	 * @method null|\string requireAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn resetAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn unsetAddress()
	 * @method null|\string fillAddress()
	 * @method null|\string getMessageIds()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn setMessageIds(null|\string|\Bitrix\Main\DB\SqlExpression $messageIds)
	 * @method bool hasMessageIds()
	 * @method bool isMessageIdsFilled()
	 * @method bool isMessageIdsChanged()
	 * @method null|\string remindActualMessageIds()
	 * @method null|\string requireMessageIds()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn resetMessageIds()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn unsetMessageIds()
	 * @method null|\string fillMessageIds()
	 * @method null|\int getUserTimezone()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn setUserTimezone(null|\int|\Bitrix\Main\DB\SqlExpression $userTimezone)
	 * @method bool hasUserTimezone()
	 * @method bool isUserTimezoneFilled()
	 * @method bool isUserTimezoneChanged()
	 * @method null|\int remindActualUserTimezone()
	 * @method null|\int requireUserTimezone()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn resetUserTimezone()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn unsetUserTimezone()
	 * @method null|\int fillUserTimezone()
	 * @method null|\string getFileIds()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn setFileIds(null|\string|\Bitrix\Main\DB\SqlExpression $fileIds)
	 * @method bool hasFileIds()
	 * @method bool isFileIdsFilled()
	 * @method bool isFileIdsChanged()
	 * @method null|\string remindActualFileIds()
	 * @method null|\string requireFileIds()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn resetFileIds()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn unsetFileIds()
	 * @method null|\string fillFileIds()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\CheckIn wakeUp($data)
	 */
	class EO_CheckIn extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\CheckInTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\CheckInTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * CheckInCollection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getUserIdList()
	 * @method \int[] fillUserId()
	 * @method \Bitrix\Main\Type\DateTime[] getDateCreateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateCreate()
	 * @method \int[] getEntityTypeList()
	 * @method \int[] fillEntityType()
	 * @method null|\string[] getLatitudeList()
	 * @method null|\string[] fillLatitude()
	 * @method null|\string[] getLongitudeList()
	 * @method null|\string[] fillLongitude()
	 * @method null|\string[] getDescriptionList()
	 * @method null|\string[] fillDescription()
	 * @method null|\string[] getAddressList()
	 * @method null|\string[] fillAddress()
	 * @method null|\string[] getMessageIdsList()
	 * @method null|\string[] fillMessageIds()
	 * @method null|\int[] getUserTimezoneList()
	 * @method null|\int[] fillUserTimezone()
	 * @method null|\string[] getFileIdsList()
	 * @method null|\string[] fillFileIds()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\CheckIn $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\CheckIn $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\CheckIn $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\CheckInCollection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckInCollection merge(?\Bitrix\StaffTrack\Internal\Model\CheckInCollection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckInCollection filter(callable $callback)
	 */
	class EO_CheckIn_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\CheckInTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\CheckInTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_CheckIn_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckInCollection fetchCollection()
	 */
	class EO_CheckIn_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckInCollection fetchCollection()
	 */
	class EO_CheckIn_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckInCollection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckInCollection wakeUpCollection($rows)
	 */
	class EO_CheckIn_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\OfficePresenceTable:stafftrack/lib/Internal/Model/OfficePresenceTable.php */
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * EO_OfficePresence
	 * @see \Bitrix\StaffTrack\Internal\Model\OfficePresenceTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence setUserId(\int|\Bitrix\Main\DB\SqlExpression $userId)
	 * @method bool hasUserId()
	 * @method bool isUserIdFilled()
	 * @method bool isUserIdChanged()
	 * @method \int getOfficeId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence setOfficeId(\int|\Bitrix\Main\DB\SqlExpression $officeId)
	 * @method bool hasOfficeId()
	 * @method bool isOfficeIdFilled()
	 * @method bool isOfficeIdChanged()
	 * @method \int remindActualOfficeId()
	 * @method \int requireOfficeId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence resetOfficeId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence unsetOfficeId()
	 * @method \int fillOfficeId()
	 * @method \Bitrix\Main\Type\DateTime getInZoneDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence setInZoneDate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $inZoneDate)
	 * @method bool hasInZoneDate()
	 * @method bool isInZoneDateFilled()
	 * @method bool isInZoneDateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualInZoneDate()
	 * @method \Bitrix\Main\Type\DateTime requireInZoneDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence resetInZoneDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence unsetInZoneDate()
	 * @method \Bitrix\Main\Type\DateTime fillInZoneDate()
	 * @method \Bitrix\Main\Type\DateTime getLastPointDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence setLastPointDate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $lastPointDate)
	 * @method bool hasLastPointDate()
	 * @method bool isLastPointDateFilled()
	 * @method bool isLastPointDateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualLastPointDate()
	 * @method \Bitrix\Main\Type\DateTime requireLastPointDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence resetLastPointDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence unsetLastPointDate()
	 * @method \Bitrix\Main\Type\DateTime fillLastPointDate()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence wakeUp($data)
	 */
	class EO_OfficePresence extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\OfficePresenceTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\OfficePresenceTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * EO_OfficePresence_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getUserIdList()
	 * @method \int[] getOfficeIdList()
	 * @method \int[] fillOfficeId()
	 * @method \Bitrix\Main\Type\DateTime[] getInZoneDateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillInZoneDate()
	 * @method \Bitrix\Main\Type\DateTime[] getLastPointDateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillLastPointDate()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\EO_OfficePresence $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\EO_OfficePresence $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\EO_OfficePresence $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence_Collection merge(?\Bitrix\StaffTrack\Internal\Model\EO_OfficePresence_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence_Collection filter(callable $callback)
	 */
	class EO_OfficePresence_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\OfficePresenceTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\OfficePresenceTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_OfficePresence_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence_Collection fetchCollection()
	 */
	class EO_OfficePresence_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence_Collection fetchCollection()
	 */
	class EO_OfficePresence_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficePresence_Collection wakeUpCollection($rows)
	 */
	class EO_OfficePresence_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\OfficePhotoTable:stafftrack/lib/Internal/Model/OfficePhotoTable.php */
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * OfficePhoto
	 * @see \Bitrix\StaffTrack\Internal\Model\OfficePhotoTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getOfficeId()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto setOfficeId(\int|\Bitrix\Main\DB\SqlExpression $officeId)
	 * @method bool hasOfficeId()
	 * @method bool isOfficeIdFilled()
	 * @method bool isOfficeIdChanged()
	 * @method \int remindActualOfficeId()
	 * @method \int requireOfficeId()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto resetOfficeId()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto unsetOfficeId()
	 * @method \int fillOfficeId()
	 * @method \int getFileId()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto setFileId(\int|\Bitrix\Main\DB\SqlExpression $fileId)
	 * @method bool hasFileId()
	 * @method bool isFileIdFilled()
	 * @method bool isFileIdChanged()
	 * @method \int remindActualFileId()
	 * @method \int requireFileId()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto resetFileId()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto unsetFileId()
	 * @method \int fillFileId()
	 * @method \int getSort()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto setSort(\int|\Bitrix\Main\DB\SqlExpression $sort)
	 * @method bool hasSort()
	 * @method bool isSortFilled()
	 * @method bool isSortChanged()
	 * @method \int remindActualSort()
	 * @method \int requireSort()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto resetSort()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto unsetSort()
	 * @method \int fillSort()
	 * @method \int getCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto setCreatedBy(\int|\Bitrix\Main\DB\SqlExpression $createdBy)
	 * @method bool hasCreatedBy()
	 * @method bool isCreatedByFilled()
	 * @method bool isCreatedByChanged()
	 * @method \int remindActualCreatedBy()
	 * @method \int requireCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto resetCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto unsetCreatedBy()
	 * @method \int fillCreatedBy()
	 * @method \Bitrix\Main\Type\DateTime getDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto setDateCreate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateCreate)
	 * @method bool hasDateCreate()
	 * @method bool isDateCreateFilled()
	 * @method bool isDateCreateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateCreate()
	 * @method \Bitrix\Main\Type\DateTime requireDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto resetDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto unsetDateCreate()
	 * @method \Bitrix\Main\Type\DateTime fillDateCreate()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\OfficePhoto wakeUp($data)
	 */
	class EO_OfficePhoto extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\OfficePhotoTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\OfficePhotoTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * OfficePhotoCollection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getOfficeIdList()
	 * @method \int[] fillOfficeId()
	 * @method \int[] getFileIdList()
	 * @method \int[] fillFileId()
	 * @method \int[] getSortList()
	 * @method \int[] fillSort()
	 * @method \int[] getCreatedByList()
	 * @method \int[] fillCreatedBy()
	 * @method \Bitrix\Main\Type\DateTime[] getDateCreateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateCreate()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\OfficePhoto $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\OfficePhoto $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\OfficePhoto $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\OfficePhotoCollection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhotoCollection merge(?\Bitrix\StaffTrack\Internal\Model\OfficePhotoCollection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhotoCollection filter(callable $callback)
	 */
	class EO_OfficePhoto_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\OfficePhotoTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\OfficePhotoTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_OfficePhoto_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhotoCollection fetchCollection()
	 */
	class EO_OfficePhoto_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhotoCollection fetchCollection()
	 */
	class EO_OfficePhoto_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhotoCollection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhoto wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficePhotoCollection wakeUpCollection($rows)
	 */
	class EO_OfficePhoto_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\OfficeTable:stafftrack/lib/Internal/Model/OfficeTable.php */
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * Office
	 * @see \Bitrix\StaffTrack\Internal\Model\OfficeTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \string getTitle()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office setTitle(\string|\Bitrix\Main\DB\SqlExpression $title)
	 * @method bool hasTitle()
	 * @method bool isTitleFilled()
	 * @method bool isTitleChanged()
	 * @method \string remindActualTitle()
	 * @method \string requireTitle()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office resetTitle()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office unsetTitle()
	 * @method \string fillTitle()
	 * @method \float getLatitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office setLatitude(\float|\Bitrix\Main\DB\SqlExpression $latitude)
	 * @method bool hasLatitude()
	 * @method bool isLatitudeFilled()
	 * @method bool isLatitudeChanged()
	 * @method \float remindActualLatitude()
	 * @method \float requireLatitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office resetLatitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office unsetLatitude()
	 * @method \float fillLatitude()
	 * @method \float getLongitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office setLongitude(\float|\Bitrix\Main\DB\SqlExpression $longitude)
	 * @method bool hasLongitude()
	 * @method bool isLongitudeFilled()
	 * @method bool isLongitudeChanged()
	 * @method \float remindActualLongitude()
	 * @method \float requireLongitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office resetLongitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office unsetLongitude()
	 * @method \float fillLongitude()
	 * @method \int getGeoRadius()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office setGeoRadius(\int|\Bitrix\Main\DB\SqlExpression $geoRadius)
	 * @method bool hasGeoRadius()
	 * @method bool isGeoRadiusFilled()
	 * @method bool isGeoRadiusChanged()
	 * @method \int remindActualGeoRadius()
	 * @method \int requireGeoRadius()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office resetGeoRadius()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office unsetGeoRadius()
	 * @method \int fillGeoRadius()
	 * @method null|\string getAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office setAddress(null|\string|\Bitrix\Main\DB\SqlExpression $address)
	 * @method bool hasAddress()
	 * @method bool isAddressFilled()
	 * @method bool isAddressChanged()
	 * @method null|\string remindActualAddress()
	 * @method null|\string requireAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office resetAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office unsetAddress()
	 * @method null|\string fillAddress()
	 * @method null|\int getWorkTimeFrom()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office setWorkTimeFrom(null|\int|\Bitrix\Main\DB\SqlExpression $workTimeFrom)
	 * @method bool hasWorkTimeFrom()
	 * @method bool isWorkTimeFromFilled()
	 * @method bool isWorkTimeFromChanged()
	 * @method null|\int remindActualWorkTimeFrom()
	 * @method null|\int requireWorkTimeFrom()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office resetWorkTimeFrom()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office unsetWorkTimeFrom()
	 * @method null|\int fillWorkTimeFrom()
	 * @method null|\int getWorkTimeTo()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office setWorkTimeTo(null|\int|\Bitrix\Main\DB\SqlExpression $workTimeTo)
	 * @method bool hasWorkTimeTo()
	 * @method bool isWorkTimeToFilled()
	 * @method bool isWorkTimeToChanged()
	 * @method null|\int remindActualWorkTimeTo()
	 * @method null|\int requireWorkTimeTo()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office resetWorkTimeTo()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office unsetWorkTimeTo()
	 * @method null|\int fillWorkTimeTo()
	 * @method \int getCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office setCreatedBy(\int|\Bitrix\Main\DB\SqlExpression $createdBy)
	 * @method bool hasCreatedBy()
	 * @method bool isCreatedByFilled()
	 * @method bool isCreatedByChanged()
	 * @method \int remindActualCreatedBy()
	 * @method \int requireCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office resetCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office unsetCreatedBy()
	 * @method \int fillCreatedBy()
	 * @method null|\int getUpdatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office setUpdatedBy(null|\int|\Bitrix\Main\DB\SqlExpression $updatedBy)
	 * @method bool hasUpdatedBy()
	 * @method bool isUpdatedByFilled()
	 * @method bool isUpdatedByChanged()
	 * @method null|\int remindActualUpdatedBy()
	 * @method null|\int requireUpdatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office resetUpdatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office unsetUpdatedBy()
	 * @method null|\int fillUpdatedBy()
	 * @method \Bitrix\Main\Type\DateTime getDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office setDateCreate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateCreate)
	 * @method bool hasDateCreate()
	 * @method bool isDateCreateFilled()
	 * @method bool isDateCreateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateCreate()
	 * @method \Bitrix\Main\Type\DateTime requireDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office resetDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office unsetDateCreate()
	 * @method \Bitrix\Main\Type\DateTime fillDateCreate()
	 * @method null|\Bitrix\Main\Type\DateTime getDateUpdate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office setDateUpdate(null|\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateUpdate)
	 * @method bool hasDateUpdate()
	 * @method bool isDateUpdateFilled()
	 * @method bool isDateUpdateChanged()
	 * @method null|\Bitrix\Main\Type\DateTime remindActualDateUpdate()
	 * @method null|\Bitrix\Main\Type\DateTime requireDateUpdate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office resetDateUpdate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office unsetDateUpdate()
	 * @method null|\Bitrix\Main\Type\DateTime fillDateUpdate()
	 * @method null|\int getSnapshotFileId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office setSnapshotFileId(null|\int|\Bitrix\Main\DB\SqlExpression $snapshotFileId)
	 * @method bool hasSnapshotFileId()
	 * @method bool isSnapshotFileIdFilled()
	 * @method bool isSnapshotFileIdChanged()
	 * @method null|\int remindActualSnapshotFileId()
	 * @method null|\int requireSnapshotFileId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office resetSnapshotFileId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office unsetSnapshotFileId()
	 * @method null|\int fillSnapshotFileId()
	 * @method null|\string getDescription()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office setDescription(null|\string|\Bitrix\Main\DB\SqlExpression $description)
	 * @method bool hasDescription()
	 * @method bool isDescriptionFilled()
	 * @method bool isDescriptionChanged()
	 * @method null|\string remindActualDescription()
	 * @method null|\string requireDescription()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office resetDescription()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office unsetDescription()
	 * @method null|\string fillDescription()
	 * @method null|\int getOfficeManagerId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office setOfficeManagerId(null|\int|\Bitrix\Main\DB\SqlExpression $officeManagerId)
	 * @method bool hasOfficeManagerId()
	 * @method bool isOfficeManagerIdFilled()
	 * @method bool isOfficeManagerIdChanged()
	 * @method null|\int remindActualOfficeManagerId()
	 * @method null|\int requireOfficeManagerId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office resetOfficeManagerId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office unsetOfficeManagerId()
	 * @method null|\int fillOfficeManagerId()
	 * @method \string getStaffVisibility()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office setStaffVisibility(\string|\Bitrix\Main\DB\SqlExpression $staffVisibility)
	 * @method bool hasStaffVisibility()
	 * @method bool isStaffVisibilityFilled()
	 * @method bool isStaffVisibilityChanged()
	 * @method \string remindActualStaffVisibility()
	 * @method \string requireStaffVisibility()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office resetStaffVisibility()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office unsetStaffVisibility()
	 * @method \string fillStaffVisibility()
	 * @method null|\int getWorkDays()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office setWorkDays(null|\int|\Bitrix\Main\DB\SqlExpression $workDays)
	 * @method bool hasWorkDays()
	 * @method bool isWorkDaysFilled()
	 * @method bool isWorkDaysChanged()
	 * @method null|\int remindActualWorkDays()
	 * @method null|\int requireWorkDays()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office resetWorkDays()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office unsetWorkDays()
	 * @method null|\int fillWorkDays()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Office set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Office reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Office unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Office wakeUp($data)
	 */
	class EO_Office extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\OfficeTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\OfficeTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * OfficeCollection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \string[] getTitleList()
	 * @method \string[] fillTitle()
	 * @method \float[] getLatitudeList()
	 * @method \float[] fillLatitude()
	 * @method \float[] getLongitudeList()
	 * @method \float[] fillLongitude()
	 * @method \int[] getGeoRadiusList()
	 * @method \int[] fillGeoRadius()
	 * @method null|\string[] getAddressList()
	 * @method null|\string[] fillAddress()
	 * @method null|\int[] getWorkTimeFromList()
	 * @method null|\int[] fillWorkTimeFrom()
	 * @method null|\int[] getWorkTimeToList()
	 * @method null|\int[] fillWorkTimeTo()
	 * @method \int[] getCreatedByList()
	 * @method \int[] fillCreatedBy()
	 * @method null|\int[] getUpdatedByList()
	 * @method null|\int[] fillUpdatedBy()
	 * @method \Bitrix\Main\Type\DateTime[] getDateCreateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateCreate()
	 * @method null|\Bitrix\Main\Type\DateTime[] getDateUpdateList()
	 * @method null|\Bitrix\Main\Type\DateTime[] fillDateUpdate()
	 * @method null|\int[] getSnapshotFileIdList()
	 * @method null|\int[] fillSnapshotFileId()
	 * @method null|\string[] getDescriptionList()
	 * @method null|\string[] fillDescription()
	 * @method null|\int[] getOfficeManagerIdList()
	 * @method null|\int[] fillOfficeManagerId()
	 * @method \string[] getStaffVisibilityList()
	 * @method \string[] fillStaffVisibility()
	 * @method null|\int[] getWorkDaysList()
	 * @method null|\int[] fillWorkDays()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Office $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Office $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Office getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Office[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Office $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\OfficeCollection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Office current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeCollection merge(?\Bitrix\StaffTrack\Internal\Model\OfficeCollection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Office|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeCollection filter(callable $callback)
	 */
	class EO_Office_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\OfficeTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\OfficeTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_Office_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeCollection fetchCollection()
	 */
	class EO_Office_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Office fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeCollection fetchCollection()
	 */
	class EO_Office_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Office createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeCollection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\OfficeCollection wakeUpCollection($rows)
	 */
	class EO_Office_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\CheckInDailyStatsTable:stafftrack/lib/Internal/Model/CheckInDailyStatsTable.php */
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * EO_CheckInDailyStats
	 * @see \Bitrix\StaffTrack\Internal\Model\CheckInDailyStatsTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats setUserId(\int|\Bitrix\Main\DB\SqlExpression $userId)
	 * @method bool hasUserId()
	 * @method bool isUserIdFilled()
	 * @method bool isUserIdChanged()
	 * @method \int remindActualUserId()
	 * @method \int requireUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats resetUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats unsetUserId()
	 * @method \int fillUserId()
	 * @method \Bitrix\Main\Type\Date getLocalDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats setLocalDate(\Bitrix\Main\Type\Date|\Bitrix\Main\DB\SqlExpression $localDate)
	 * @method bool hasLocalDate()
	 * @method bool isLocalDateFilled()
	 * @method bool isLocalDateChanged()
	 * @method \Bitrix\Main\Type\Date remindActualLocalDate()
	 * @method \Bitrix\Main\Type\Date requireLocalDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats resetLocalDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats unsetLocalDate()
	 * @method \Bitrix\Main\Type\Date fillLocalDate()
	 * @method \int getCnt()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats setCnt(\int|\Bitrix\Main\DB\SqlExpression $cnt)
	 * @method bool hasCnt()
	 * @method bool isCntFilled()
	 * @method bool isCntChanged()
	 * @method \int remindActualCnt()
	 * @method \int requireCnt()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats resetCnt()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats unsetCnt()
	 * @method \int fillCnt()
	 * @method \int getHasOpenEnter()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats setHasOpenEnter(\int|\Bitrix\Main\DB\SqlExpression $hasOpenEnter)
	 * @method bool hasHasOpenEnter()
	 * @method bool isHasOpenEnterFilled()
	 * @method bool isHasOpenEnterChanged()
	 * @method \int remindActualHasOpenEnter()
	 * @method \int requireHasOpenEnter()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats resetHasOpenEnter()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats unsetHasOpenEnter()
	 * @method \int fillHasOpenEnter()
	 * @method \int getLastCheckInId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats setLastCheckInId(\int|\Bitrix\Main\DB\SqlExpression $lastCheckInId)
	 * @method bool hasLastCheckInId()
	 * @method bool isLastCheckInIdFilled()
	 * @method bool isLastCheckInIdChanged()
	 * @method \int remindActualLastCheckInId()
	 * @method \int requireLastCheckInId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats resetLastCheckInId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats unsetLastCheckInId()
	 * @method \int fillLastCheckInId()
	 * @method null|\int getManualCnt()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats setManualCnt(null|\int|\Bitrix\Main\DB\SqlExpression $manualCnt)
	 * @method bool hasManualCnt()
	 * @method bool isManualCntFilled()
	 * @method bool isManualCntChanged()
	 * @method null|\int remindActualManualCnt()
	 * @method null|\int requireManualCnt()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats resetManualCnt()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats unsetManualCnt()
	 * @method null|\int fillManualCnt()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats wakeUp($data)
	 */
	class EO_CheckInDailyStats extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\CheckInDailyStatsTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\CheckInDailyStatsTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * EO_CheckInDailyStats_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getUserIdList()
	 * @method \int[] fillUserId()
	 * @method \Bitrix\Main\Type\Date[] getLocalDateList()
	 * @method \Bitrix\Main\Type\Date[] fillLocalDate()
	 * @method \int[] getCntList()
	 * @method \int[] fillCnt()
	 * @method \int[] getHasOpenEnterList()
	 * @method \int[] fillHasOpenEnter()
	 * @method \int[] getLastCheckInIdList()
	 * @method \int[] fillLastCheckInId()
	 * @method null|\int[] getManualCntList()
	 * @method null|\int[] fillManualCnt()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats_Collection merge(?\Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats_Collection filter(callable $callback)
	 */
	class EO_CheckInDailyStats_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\CheckInDailyStatsTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\CheckInDailyStatsTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_CheckInDailyStats_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats_Collection fetchCollection()
	 */
	class EO_CheckInDailyStats_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats_Collection fetchCollection()
	 */
	class EO_CheckInDailyStats_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInDailyStats_Collection wakeUpCollection($rows)
	 */
	class EO_CheckInDailyStats_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\CheckInByDayTable:stafftrack/lib/Internal/Model/CheckInByDayTable.php */
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * EO_CheckInByDay
	 * @see \Bitrix\StaffTrack\Internal\Model\CheckInByDayTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay setUserId(\int|\Bitrix\Main\DB\SqlExpression $userId)
	 * @method bool hasUserId()
	 * @method bool isUserIdFilled()
	 * @method bool isUserIdChanged()
	 * @method \int remindActualUserId()
	 * @method \int requireUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay resetUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay unsetUserId()
	 * @method \int fillUserId()
	 * @method \Bitrix\Main\Type\DateTime getDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay setDateCreate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateCreate)
	 * @method bool hasDateCreate()
	 * @method bool isDateCreateFilled()
	 * @method bool isDateCreateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateCreate()
	 * @method \Bitrix\Main\Type\DateTime requireDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay resetDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay unsetDateCreate()
	 * @method \Bitrix\Main\Type\DateTime fillDateCreate()
	 * @method \Bitrix\Main\Type\DateTime getDateEnd()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay setDateEnd(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateEnd)
	 * @method bool hasDateEnd()
	 * @method bool isDateEndFilled()
	 * @method bool isDateEndChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateEnd()
	 * @method \Bitrix\Main\Type\DateTime requireDateEnd()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay resetDateEnd()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay unsetDateEnd()
	 * @method \Bitrix\Main\Type\DateTime fillDateEnd()
	 * @method \string getGeoData()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay setGeoData(\string|\Bitrix\Main\DB\SqlExpression $geoData)
	 * @method bool hasGeoData()
	 * @method bool isGeoDataFilled()
	 * @method bool isGeoDataChanged()
	 * @method \string remindActualGeoData()
	 * @method \string requireGeoData()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay resetGeoData()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay unsetGeoData()
	 * @method \string fillGeoData()
	 * @method \int getCnt()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay setCnt(\int|\Bitrix\Main\DB\SqlExpression $cnt)
	 * @method bool hasCnt()
	 * @method bool isCntFilled()
	 * @method bool isCntChanged()
	 * @method \int remindActualCnt()
	 * @method \int requireCnt()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay resetCnt()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay unsetCnt()
	 * @method \int fillCnt()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay wakeUp($data)
	 */
	class EO_CheckInByDay extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\CheckInByDayTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\CheckInByDayTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * EO_CheckInByDay_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getUserIdList()
	 * @method \int[] fillUserId()
	 * @method \Bitrix\Main\Type\DateTime[] getDateCreateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateCreate()
	 * @method \Bitrix\Main\Type\DateTime[] getDateEndList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateEnd()
	 * @method \string[] getGeoDataList()
	 * @method \string[] fillGeoData()
	 * @method \int[] getCntList()
	 * @method \int[] fillCnt()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay_Collection merge(?\Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay_Collection filter(callable $callback)
	 */
	class EO_CheckInByDay_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\CheckInByDayTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\CheckInByDayTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_CheckInByDay_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay_Collection fetchCollection()
	 */
	class EO_CheckInByDay_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay_Collection fetchCollection()
	 */
	class EO_CheckInByDay_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_CheckInByDay_Collection wakeUpCollection($rows)
	 */
	class EO_CheckInByDay_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\ZoneDriverTable:stafftrack/lib/Internal/Model/Delivery/ZoneDriverTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_ZoneDriver
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\ZoneDriverTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getZoneId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver setZoneId(\int|\Bitrix\Main\DB\SqlExpression $zoneId)
	 * @method bool hasZoneId()
	 * @method bool isZoneIdFilled()
	 * @method bool isZoneIdChanged()
	 * @method \int remindActualZoneId()
	 * @method \int requireZoneId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver resetZoneId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver unsetZoneId()
	 * @method \int fillZoneId()
	 * @method \int getUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver setUserId(\int|\Bitrix\Main\DB\SqlExpression $userId)
	 * @method bool hasUserId()
	 * @method bool isUserIdFilled()
	 * @method bool isUserIdChanged()
	 * @method \int remindActualUserId()
	 * @method \int requireUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver resetUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver unsetUserId()
	 * @method \int fillUserId()
	 * @method \int getSort()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver setSort(\int|\Bitrix\Main\DB\SqlExpression $sort)
	 * @method bool hasSort()
	 * @method bool isSortFilled()
	 * @method bool isSortChanged()
	 * @method \int remindActualSort()
	 * @method \int requireSort()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver resetSort()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver unsetSort()
	 * @method \int fillSort()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver wakeUp($data)
	 */
	class EO_ZoneDriver extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\ZoneDriverTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\ZoneDriverTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_ZoneDriver_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getZoneIdList()
	 * @method \int[] fillZoneId()
	 * @method \int[] getUserIdList()
	 * @method \int[] fillUserId()
	 * @method \int[] getSortList()
	 * @method \int[] fillSort()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver_Collection filter(callable $callback)
	 */
	class EO_ZoneDriver_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\ZoneDriverTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\ZoneDriverTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_ZoneDriver_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver_Collection fetchCollection()
	 */
	class EO_ZoneDriver_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver_Collection fetchCollection()
	 */
	class EO_ZoneDriver_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver_Collection wakeUpCollection($rows)
	 */
	class EO_ZoneDriver_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\IssueTable:stafftrack/lib/Internal/Model/Delivery/IssueTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Issue
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\IssueTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue setRunId(\int|\Bitrix\Main\DB\SqlExpression $runId)
	 * @method bool hasRunId()
	 * @method bool isRunIdFilled()
	 * @method bool isRunIdChanged()
	 * @method \int remindActualRunId()
	 * @method \int requireRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue resetRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue unsetRunId()
	 * @method \int fillRunId()
	 * @method \Bitrix\Main\Type\DateTime getIssuedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue setIssuedAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $issuedAt)
	 * @method bool hasIssuedAt()
	 * @method bool isIssuedAtFilled()
	 * @method bool isIssuedAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualIssuedAt()
	 * @method \Bitrix\Main\Type\DateTime requireIssuedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue resetIssuedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue unsetIssuedAt()
	 * @method \Bitrix\Main\Type\DateTime fillIssuedAt()
	 * @method \int getIssuedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue setIssuedBy(\int|\Bitrix\Main\DB\SqlExpression $issuedBy)
	 * @method bool hasIssuedBy()
	 * @method bool isIssuedByFilled()
	 * @method bool isIssuedByChanged()
	 * @method \int remindActualIssuedBy()
	 * @method \int requireIssuedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue resetIssuedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue unsetIssuedBy()
	 * @method \int fillIssuedBy()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue wakeUp($data)
	 */
	class EO_Issue extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\IssueTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\IssueTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Issue_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getRunIdList()
	 * @method \int[] fillRunId()
	 * @method \Bitrix\Main\Type\DateTime[] getIssuedAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillIssuedAt()
	 * @method \int[] getIssuedByList()
	 * @method \int[] fillIssuedBy()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue_Collection filter(callable $callback)
	 */
	class EO_Issue_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\IssueTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\IssueTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_Issue_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue_Collection fetchCollection()
	 */
	class EO_Issue_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue_Collection fetchCollection()
	 */
	class EO_Issue_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Issue_Collection wakeUpCollection($rows)
	 */
	class EO_Issue_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\RunTable:stafftrack/lib/Internal/Model/Delivery/RunTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Run
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\RunTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \Bitrix\Main\Type\Date getRunDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run setRunDate(\Bitrix\Main\Type\Date|\Bitrix\Main\DB\SqlExpression $runDate)
	 * @method bool hasRunDate()
	 * @method bool isRunDateFilled()
	 * @method bool isRunDateChanged()
	 * @method \Bitrix\Main\Type\Date remindActualRunDate()
	 * @method \Bitrix\Main\Type\Date requireRunDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run resetRunDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run unsetRunDate()
	 * @method \Bitrix\Main\Type\Date fillRunDate()
	 * @method \int getAuthorId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run setAuthorId(\int|\Bitrix\Main\DB\SqlExpression $authorId)
	 * @method bool hasAuthorId()
	 * @method bool isAuthorIdFilled()
	 * @method bool isAuthorIdChanged()
	 * @method \int remindActualAuthorId()
	 * @method \int requireAuthorId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run resetAuthorId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run unsetAuthorId()
	 * @method \int fillAuthorId()
	 * @method \string getStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run setStatus(\string|\Bitrix\Main\DB\SqlExpression $status)
	 * @method bool hasStatus()
	 * @method bool isStatusFilled()
	 * @method bool isStatusChanged()
	 * @method \string remindActualStatus()
	 * @method \string requireStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run resetStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run unsetStatus()
	 * @method \string fillStatus()
	 * @method \Bitrix\Main\Type\DateTime getDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run setDateCreate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateCreate)
	 * @method bool hasDateCreate()
	 * @method bool isDateCreateFilled()
	 * @method bool isDateCreateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateCreate()
	 * @method \Bitrix\Main\Type\DateTime requireDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run resetDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run unsetDateCreate()
	 * @method \Bitrix\Main\Type\DateTime fillDateCreate()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run wakeUp($data)
	 */
	class EO_Run extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\RunTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\RunTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Run_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \Bitrix\Main\Type\Date[] getRunDateList()
	 * @method \Bitrix\Main\Type\Date[] fillRunDate()
	 * @method \int[] getAuthorIdList()
	 * @method \int[] fillAuthorId()
	 * @method \string[] getStatusList()
	 * @method \string[] fillStatus()
	 * @method \Bitrix\Main\Type\DateTime[] getDateCreateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateCreate()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run_Collection filter(callable $callback)
	 */
	class EO_Run_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\RunTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\RunTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_Run_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run_Collection fetchCollection()
	 */
	class EO_Run_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run_Collection fetchCollection()
	 */
	class EO_Run_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run_Collection wakeUpCollection($rows)
	 */
	class EO_Run_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\ZoneTable:stafftrack/lib/Internal/Model/Delivery/ZoneTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Zone
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\ZoneTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \string getTitle()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone setTitle(\string|\Bitrix\Main\DB\SqlExpression $title)
	 * @method bool hasTitle()
	 * @method bool isTitleFilled()
	 * @method bool isTitleChanged()
	 * @method \string remindActualTitle()
	 * @method \string requireTitle()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone resetTitle()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone unsetTitle()
	 * @method \string fillTitle()
	 * @method \string getColor()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone setColor(\string|\Bitrix\Main\DB\SqlExpression $color)
	 * @method bool hasColor()
	 * @method bool isColorFilled()
	 * @method bool isColorChanged()
	 * @method \string remindActualColor()
	 * @method \string requireColor()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone resetColor()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone unsetColor()
	 * @method \string fillColor()
	 * @method \string getParts()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone setParts(\string|\Bitrix\Main\DB\SqlExpression $parts)
	 * @method bool hasParts()
	 * @method bool isPartsFilled()
	 * @method bool isPartsChanged()
	 * @method \string remindActualParts()
	 * @method \string requireParts()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone resetParts()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone unsetParts()
	 * @method \string fillParts()
	 * @method \float getMinLat()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone setMinLat(\float|\Bitrix\Main\DB\SqlExpression $minLat)
	 * @method bool hasMinLat()
	 * @method bool isMinLatFilled()
	 * @method bool isMinLatChanged()
	 * @method \float remindActualMinLat()
	 * @method \float requireMinLat()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone resetMinLat()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone unsetMinLat()
	 * @method \float fillMinLat()
	 * @method \float getMaxLat()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone setMaxLat(\float|\Bitrix\Main\DB\SqlExpression $maxLat)
	 * @method bool hasMaxLat()
	 * @method bool isMaxLatFilled()
	 * @method bool isMaxLatChanged()
	 * @method \float remindActualMaxLat()
	 * @method \float requireMaxLat()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone resetMaxLat()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone unsetMaxLat()
	 * @method \float fillMaxLat()
	 * @method \float getMinLon()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone setMinLon(\float|\Bitrix\Main\DB\SqlExpression $minLon)
	 * @method bool hasMinLon()
	 * @method bool isMinLonFilled()
	 * @method bool isMinLonChanged()
	 * @method \float remindActualMinLon()
	 * @method \float requireMinLon()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone resetMinLon()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone unsetMinLon()
	 * @method \float fillMinLon()
	 * @method \float getMaxLon()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone setMaxLon(\float|\Bitrix\Main\DB\SqlExpression $maxLon)
	 * @method bool hasMaxLon()
	 * @method bool isMaxLonFilled()
	 * @method bool isMaxLonChanged()
	 * @method \float remindActualMaxLon()
	 * @method \float requireMaxLon()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone resetMaxLon()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone unsetMaxLon()
	 * @method \float fillMaxLon()
	 * @method \int getCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone setCreatedBy(\int|\Bitrix\Main\DB\SqlExpression $createdBy)
	 * @method bool hasCreatedBy()
	 * @method bool isCreatedByFilled()
	 * @method bool isCreatedByChanged()
	 * @method \int remindActualCreatedBy()
	 * @method \int requireCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone resetCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone unsetCreatedBy()
	 * @method \int fillCreatedBy()
	 * @method \Bitrix\Main\Type\DateTime getDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone setDateCreate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateCreate)
	 * @method bool hasDateCreate()
	 * @method bool isDateCreateFilled()
	 * @method bool isDateCreateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateCreate()
	 * @method \Bitrix\Main\Type\DateTime requireDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone resetDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone unsetDateCreate()
	 * @method \Bitrix\Main\Type\DateTime fillDateCreate()
	 * @method null|\Bitrix\Main\Type\DateTime getDateUpdate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone setDateUpdate(null|\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateUpdate)
	 * @method bool hasDateUpdate()
	 * @method bool isDateUpdateFilled()
	 * @method bool isDateUpdateChanged()
	 * @method null|\Bitrix\Main\Type\DateTime remindActualDateUpdate()
	 * @method null|\Bitrix\Main\Type\DateTime requireDateUpdate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone resetDateUpdate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone unsetDateUpdate()
	 * @method null|\Bitrix\Main\Type\DateTime fillDateUpdate()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone wakeUp($data)
	 */
	class EO_Zone extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\ZoneTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\ZoneTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Zone_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \string[] getTitleList()
	 * @method \string[] fillTitle()
	 * @method \string[] getColorList()
	 * @method \string[] fillColor()
	 * @method \string[] getPartsList()
	 * @method \string[] fillParts()
	 * @method \float[] getMinLatList()
	 * @method \float[] fillMinLat()
	 * @method \float[] getMaxLatList()
	 * @method \float[] fillMaxLat()
	 * @method \float[] getMinLonList()
	 * @method \float[] fillMinLon()
	 * @method \float[] getMaxLonList()
	 * @method \float[] fillMaxLon()
	 * @method \int[] getCreatedByList()
	 * @method \int[] fillCreatedBy()
	 * @method \Bitrix\Main\Type\DateTime[] getDateCreateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateCreate()
	 * @method null|\Bitrix\Main\Type\DateTime[] getDateUpdateList()
	 * @method null|\Bitrix\Main\Type\DateTime[] fillDateUpdate()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone_Collection filter(callable $callback)
	 */
	class EO_Zone_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\ZoneTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\ZoneTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_Zone_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone_Collection fetchCollection()
	 */
	class EO_Zone_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone_Collection fetchCollection()
	 */
	class EO_Zone_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone_Collection wakeUpCollection($rows)
	 */
	class EO_Zone_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\StopTable:stafftrack/lib/Internal/Model/Delivery/StopTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Stop
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\StopTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setRunId(\int|\Bitrix\Main\DB\SqlExpression $runId)
	 * @method bool hasRunId()
	 * @method bool isRunIdFilled()
	 * @method bool isRunIdChanged()
	 * @method \int remindActualRunId()
	 * @method \int requireRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetRunId()
	 * @method \int fillRunId()
	 * @method \Bitrix\Main\Type\Date getDeliveryDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setDeliveryDate(\Bitrix\Main\Type\Date|\Bitrix\Main\DB\SqlExpression $deliveryDate)
	 * @method bool hasDeliveryDate()
	 * @method bool isDeliveryDateFilled()
	 * @method bool isDeliveryDateChanged()
	 * @method \Bitrix\Main\Type\Date remindActualDeliveryDate()
	 * @method \Bitrix\Main\Type\Date requireDeliveryDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetDeliveryDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetDeliveryDate()
	 * @method \Bitrix\Main\Type\Date fillDeliveryDate()
	 * @method \int getDealId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setDealId(\int|\Bitrix\Main\DB\SqlExpression $dealId)
	 * @method bool hasDealId()
	 * @method bool isDealIdFilled()
	 * @method bool isDealIdChanged()
	 * @method \int remindActualDealId()
	 * @method \int requireDealId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetDealId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetDealId()
	 * @method \int fillDealId()
	 * @method \string getClientType()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setClientType(\string|\Bitrix\Main\DB\SqlExpression $clientType)
	 * @method bool hasClientType()
	 * @method bool isClientTypeFilled()
	 * @method bool isClientTypeChanged()
	 * @method \string remindActualClientType()
	 * @method \string requireClientType()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetClientType()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetClientType()
	 * @method \string fillClientType()
	 * @method \int getClientId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setClientId(\int|\Bitrix\Main\DB\SqlExpression $clientId)
	 * @method bool hasClientId()
	 * @method bool isClientIdFilled()
	 * @method bool isClientIdChanged()
	 * @method \int remindActualClientId()
	 * @method \int requireClientId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetClientId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetClientId()
	 * @method \int fillClientId()
	 * @method \string getAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setAddress(\string|\Bitrix\Main\DB\SqlExpression $address)
	 * @method bool hasAddress()
	 * @method bool isAddressFilled()
	 * @method bool isAddressChanged()
	 * @method \string remindActualAddress()
	 * @method \string requireAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetAddress()
	 * @method \string fillAddress()
	 * @method null|\float getLatitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setLatitude(null|\float|\Bitrix\Main\DB\SqlExpression $latitude)
	 * @method bool hasLatitude()
	 * @method bool isLatitudeFilled()
	 * @method bool isLatitudeChanged()
	 * @method null|\float remindActualLatitude()
	 * @method null|\float requireLatitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetLatitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetLatitude()
	 * @method null|\float fillLatitude()
	 * @method null|\float getLongitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setLongitude(null|\float|\Bitrix\Main\DB\SqlExpression $longitude)
	 * @method bool hasLongitude()
	 * @method bool isLongitudeFilled()
	 * @method bool isLongitudeChanged()
	 * @method null|\float remindActualLongitude()
	 * @method null|\float requireLongitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetLongitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetLongitude()
	 * @method null|\float fillLongitude()
	 * @method null|\int getWindowFrom()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setWindowFrom(null|\int|\Bitrix\Main\DB\SqlExpression $windowFrom)
	 * @method bool hasWindowFrom()
	 * @method bool isWindowFromFilled()
	 * @method bool isWindowFromChanged()
	 * @method null|\int remindActualWindowFrom()
	 * @method null|\int requireWindowFrom()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetWindowFrom()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetWindowFrom()
	 * @method null|\int fillWindowFrom()
	 * @method null|\int getWindowTo()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setWindowTo(null|\int|\Bitrix\Main\DB\SqlExpression $windowTo)
	 * @method bool hasWindowTo()
	 * @method bool isWindowToFilled()
	 * @method bool isWindowToChanged()
	 * @method null|\int remindActualWindowTo()
	 * @method null|\int requireWindowTo()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetWindowTo()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetWindowTo()
	 * @method null|\int fillWindowTo()
	 * @method null|\int getDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setDriverId(null|\int|\Bitrix\Main\DB\SqlExpression $driverId)
	 * @method bool hasDriverId()
	 * @method bool isDriverIdFilled()
	 * @method bool isDriverIdChanged()
	 * @method null|\int remindActualDriverId()
	 * @method null|\int requireDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetDriverId()
	 * @method null|\int fillDriverId()
	 * @method null|\string getReasonCode()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setReasonCode(null|\string|\Bitrix\Main\DB\SqlExpression $reasonCode)
	 * @method bool hasReasonCode()
	 * @method bool isReasonCodeFilled()
	 * @method bool isReasonCodeChanged()
	 * @method null|\string remindActualReasonCode()
	 * @method null|\string requireReasonCode()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetReasonCode()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetReasonCode()
	 * @method null|\string fillReasonCode()
	 * @method null|\int getReasonZoneId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setReasonZoneId(null|\int|\Bitrix\Main\DB\SqlExpression $reasonZoneId)
	 * @method bool hasReasonZoneId()
	 * @method bool isReasonZoneIdFilled()
	 * @method bool isReasonZoneIdChanged()
	 * @method null|\int remindActualReasonZoneId()
	 * @method null|\int requireReasonZoneId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetReasonZoneId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetReasonZoneId()
	 * @method null|\int fillReasonZoneId()
	 * @method \int getIsPinned()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setIsPinned(\int|\Bitrix\Main\DB\SqlExpression $isPinned)
	 * @method bool hasIsPinned()
	 * @method bool isIsPinnedFilled()
	 * @method bool isIsPinnedChanged()
	 * @method \int remindActualIsPinned()
	 * @method \int requireIsPinned()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetIsPinned()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetIsPinned()
	 * @method \int fillIsPinned()
	 * @method null|\int getIssueId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setIssueId(null|\int|\Bitrix\Main\DB\SqlExpression $issueId)
	 * @method bool hasIssueId()
	 * @method bool isIssueIdFilled()
	 * @method bool isIssueIdChanged()
	 * @method null|\int remindActualIssueId()
	 * @method null|\int requireIssueId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetIssueId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetIssueId()
	 * @method null|\int fillIssueId()
	 * @method null|\int getActivityId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setActivityId(null|\int|\Bitrix\Main\DB\SqlExpression $activityId)
	 * @method bool hasActivityId()
	 * @method bool isActivityIdFilled()
	 * @method bool isActivityIdChanged()
	 * @method null|\int remindActualActivityId()
	 * @method null|\int requireActivityId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetActivityId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetActivityId()
	 * @method null|\int fillActivityId()
	 * @method \string getCrmMark()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setCrmMark(\string|\Bitrix\Main\DB\SqlExpression $crmMark)
	 * @method bool hasCrmMark()
	 * @method bool isCrmMarkFilled()
	 * @method bool isCrmMarkChanged()
	 * @method \string remindActualCrmMark()
	 * @method \string requireCrmMark()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetCrmMark()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetCrmMark()
	 * @method \string fillCrmMark()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop wakeUp($data)
	 */
	class EO_Stop extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\StopTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\StopTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Stop_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getRunIdList()
	 * @method \int[] fillRunId()
	 * @method \Bitrix\Main\Type\Date[] getDeliveryDateList()
	 * @method \Bitrix\Main\Type\Date[] fillDeliveryDate()
	 * @method \int[] getDealIdList()
	 * @method \int[] fillDealId()
	 * @method \string[] getClientTypeList()
	 * @method \string[] fillClientType()
	 * @method \int[] getClientIdList()
	 * @method \int[] fillClientId()
	 * @method \string[] getAddressList()
	 * @method \string[] fillAddress()
	 * @method null|\float[] getLatitudeList()
	 * @method null|\float[] fillLatitude()
	 * @method null|\float[] getLongitudeList()
	 * @method null|\float[] fillLongitude()
	 * @method null|\int[] getWindowFromList()
	 * @method null|\int[] fillWindowFrom()
	 * @method null|\int[] getWindowToList()
	 * @method null|\int[] fillWindowTo()
	 * @method null|\int[] getDriverIdList()
	 * @method null|\int[] fillDriverId()
	 * @method null|\string[] getReasonCodeList()
	 * @method null|\string[] fillReasonCode()
	 * @method null|\int[] getReasonZoneIdList()
	 * @method null|\int[] fillReasonZoneId()
	 * @method \int[] getIsPinnedList()
	 * @method \int[] fillIsPinned()
	 * @method null|\int[] getIssueIdList()
	 * @method null|\int[] fillIssueId()
	 * @method null|\int[] getActivityIdList()
	 * @method null|\int[] fillActivityId()
	 * @method \string[] getCrmMarkList()
	 * @method \string[] fillCrmMark()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop_Collection filter(callable $callback)
	 */
	class EO_Stop_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\StopTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\StopTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_Stop_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop_Collection fetchCollection()
	 */
	class EO_Stop_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop_Collection fetchCollection()
	 */
	class EO_Stop_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop_Collection wakeUpCollection($rows)
	 */
	class EO_Stop_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\AddressTable:stafftrack/lib/Internal/Model/AddressTable.php */
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * EO_Address
	 * @see \Bitrix\StaffTrack\Internal\Model\AddressTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \string getGeohashKey()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address setGeohashKey(\string|\Bitrix\Main\DB\SqlExpression $geohashKey)
	 * @method bool hasGeohashKey()
	 * @method bool isGeohashKeyFilled()
	 * @method bool isGeohashKeyChanged()
	 * @method null|\string getAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address setAddress(null|\string|\Bitrix\Main\DB\SqlExpression $address)
	 * @method bool hasAddress()
	 * @method bool isAddressFilled()
	 * @method bool isAddressChanged()
	 * @method null|\string remindActualAddress()
	 * @method null|\string requireAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address resetAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address unsetAddress()
	 * @method null|\string fillAddress()
	 * @method \int getStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address setStatus(\int|\Bitrix\Main\DB\SqlExpression $status)
	 * @method bool hasStatus()
	 * @method bool isStatusFilled()
	 * @method bool isStatusChanged()
	 * @method \int remindActualStatus()
	 * @method \int requireStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address resetStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address unsetStatus()
	 * @method \int fillStatus()
	 * @method \Bitrix\Main\Type\DateTime getDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address setDateCreate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateCreate)
	 * @method bool hasDateCreate()
	 * @method bool isDateCreateFilled()
	 * @method bool isDateCreateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateCreate()
	 * @method \Bitrix\Main\Type\DateTime requireDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address resetDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address unsetDateCreate()
	 * @method \Bitrix\Main\Type\DateTime fillDateCreate()
	 * @method null|\Bitrix\Main\Type\DateTime getDateResolve()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address setDateResolve(null|\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateResolve)
	 * @method bool hasDateResolve()
	 * @method bool isDateResolveFilled()
	 * @method bool isDateResolveChanged()
	 * @method null|\Bitrix\Main\Type\DateTime remindActualDateResolve()
	 * @method null|\Bitrix\Main\Type\DateTime requireDateResolve()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address resetDateResolve()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address unsetDateResolve()
	 * @method null|\Bitrix\Main\Type\DateTime fillDateResolve()
	 * @method \Bitrix\Main\Type\DateTime getLastUsed()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address setLastUsed(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $lastUsed)
	 * @method bool hasLastUsed()
	 * @method bool isLastUsedFilled()
	 * @method bool isLastUsedChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualLastUsed()
	 * @method \Bitrix\Main\Type\DateTime requireLastUsed()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address resetLastUsed()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address unsetLastUsed()
	 * @method \Bitrix\Main\Type\DateTime fillLastUsed()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\EO_Address wakeUp($data)
	 */
	class EO_Address extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\AddressTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\AddressTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * EO_Address_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \string[] getGeohashKeyList()
	 * @method null|\string[] getAddressList()
	 * @method null|\string[] fillAddress()
	 * @method \int[] getStatusList()
	 * @method \int[] fillStatus()
	 * @method \Bitrix\Main\Type\DateTime[] getDateCreateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateCreate()
	 * @method null|\Bitrix\Main\Type\DateTime[] getDateResolveList()
	 * @method null|\Bitrix\Main\Type\DateTime[] fillDateResolve()
	 * @method \Bitrix\Main\Type\DateTime[] getLastUsedList()
	 * @method \Bitrix\Main\Type\DateTime[] fillLastUsed()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\EO_Address $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\EO_Address $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\EO_Address $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\EO_Address_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address_Collection merge(?\Bitrix\StaffTrack\Internal\Model\EO_Address_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address_Collection filter(callable $callback)
	 */
	class EO_Address_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\AddressTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\AddressTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_Address_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address_Collection fetchCollection()
	 */
	class EO_Address_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address_Collection fetchCollection()
	 */
	class EO_Address_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_Address_Collection wakeUpCollection($rows)
	 */
	class EO_Address_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\OfficeAccessRequestTable:stafftrack/lib/Internal/Model/OfficeAccessRequestTable.php */
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * EO_OfficeAccessRequest
	 * @see \Bitrix\StaffTrack\Internal\Model\OfficeAccessRequestTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getOfficeId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest setOfficeId(\int|\Bitrix\Main\DB\SqlExpression $officeId)
	 * @method bool hasOfficeId()
	 * @method bool isOfficeIdFilled()
	 * @method bool isOfficeIdChanged()
	 * @method \int remindActualOfficeId()
	 * @method \int requireOfficeId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest resetOfficeId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest unsetOfficeId()
	 * @method \int fillOfficeId()
	 * @method \int getUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest setUserId(\int|\Bitrix\Main\DB\SqlExpression $userId)
	 * @method bool hasUserId()
	 * @method bool isUserIdFilled()
	 * @method bool isUserIdChanged()
	 * @method \int remindActualUserId()
	 * @method \int requireUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest resetUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest unsetUserId()
	 * @method \int fillUserId()
	 * @method \string getStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest setStatus(\string|\Bitrix\Main\DB\SqlExpression $status)
	 * @method bool hasStatus()
	 * @method bool isStatusFilled()
	 * @method bool isStatusChanged()
	 * @method \string remindActualStatus()
	 * @method \string requireStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest resetStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest unsetStatus()
	 * @method \string fillStatus()
	 * @method \int getRevision()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest setRevision(\int|\Bitrix\Main\DB\SqlExpression $revision)
	 * @method bool hasRevision()
	 * @method bool isRevisionFilled()
	 * @method bool isRevisionChanged()
	 * @method \int remindActualRevision()
	 * @method \int requireRevision()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest resetRevision()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest unsetRevision()
	 * @method \int fillRevision()
	 * @method \Bitrix\Main\Type\DateTime getRequestedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest setRequestedAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $requestedAt)
	 * @method bool hasRequestedAt()
	 * @method bool isRequestedAtFilled()
	 * @method bool isRequestedAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualRequestedAt()
	 * @method \Bitrix\Main\Type\DateTime requireRequestedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest resetRequestedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest unsetRequestedAt()
	 * @method \Bitrix\Main\Type\DateTime fillRequestedAt()
	 * @method null|\int getDecidedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest setDecidedBy(null|\int|\Bitrix\Main\DB\SqlExpression $decidedBy)
	 * @method bool hasDecidedBy()
	 * @method bool isDecidedByFilled()
	 * @method bool isDecidedByChanged()
	 * @method null|\int remindActualDecidedBy()
	 * @method null|\int requireDecidedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest resetDecidedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest unsetDecidedBy()
	 * @method null|\int fillDecidedBy()
	 * @method null|\Bitrix\Main\Type\DateTime getDecidedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest setDecidedAt(null|\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $decidedAt)
	 * @method bool hasDecidedAt()
	 * @method bool isDecidedAtFilled()
	 * @method bool isDecidedAtChanged()
	 * @method null|\Bitrix\Main\Type\DateTime remindActualDecidedAt()
	 * @method null|\Bitrix\Main\Type\DateTime requireDecidedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest resetDecidedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest unsetDecidedAt()
	 * @method null|\Bitrix\Main\Type\DateTime fillDecidedAt()
	 * @method \string getGrantMethod()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest setGrantMethod(\string|\Bitrix\Main\DB\SqlExpression $grantMethod)
	 * @method bool hasGrantMethod()
	 * @method bool isGrantMethodFilled()
	 * @method bool isGrantMethodChanged()
	 * @method \string remindActualGrantMethod()
	 * @method \string requireGrantMethod()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest resetGrantMethod()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest unsetGrantMethod()
	 * @method \string fillGrantMethod()
	 * @method null|\int getRevokedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest setRevokedBy(null|\int|\Bitrix\Main\DB\SqlExpression $revokedBy)
	 * @method bool hasRevokedBy()
	 * @method bool isRevokedByFilled()
	 * @method bool isRevokedByChanged()
	 * @method null|\int remindActualRevokedBy()
	 * @method null|\int requireRevokedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest resetRevokedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest unsetRevokedBy()
	 * @method null|\int fillRevokedBy()
	 * @method null|\Bitrix\Main\Type\DateTime getRevokedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest setRevokedAt(null|\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $revokedAt)
	 * @method bool hasRevokedAt()
	 * @method bool isRevokedAtFilled()
	 * @method bool isRevokedAtChanged()
	 * @method null|\Bitrix\Main\Type\DateTime remindActualRevokedAt()
	 * @method null|\Bitrix\Main\Type\DateTime requireRevokedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest resetRevokedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest unsetRevokedAt()
	 * @method null|\Bitrix\Main\Type\DateTime fillRevokedAt()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest wakeUp($data)
	 */
	class EO_OfficeAccessRequest extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\OfficeAccessRequestTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\OfficeAccessRequestTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * EO_OfficeAccessRequest_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getOfficeIdList()
	 * @method \int[] fillOfficeId()
	 * @method \int[] getUserIdList()
	 * @method \int[] fillUserId()
	 * @method \string[] getStatusList()
	 * @method \string[] fillStatus()
	 * @method \int[] getRevisionList()
	 * @method \int[] fillRevision()
	 * @method \Bitrix\Main\Type\DateTime[] getRequestedAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillRequestedAt()
	 * @method null|\int[] getDecidedByList()
	 * @method null|\int[] fillDecidedBy()
	 * @method null|\Bitrix\Main\Type\DateTime[] getDecidedAtList()
	 * @method null|\Bitrix\Main\Type\DateTime[] fillDecidedAt()
	 * @method \string[] getGrantMethodList()
	 * @method \string[] fillGrantMethod()
	 * @method null|\int[] getRevokedByList()
	 * @method null|\int[] fillRevokedBy()
	 * @method null|\Bitrix\Main\Type\DateTime[] getRevokedAtList()
	 * @method null|\Bitrix\Main\Type\DateTime[] fillRevokedAt()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest_Collection merge(?\Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest_Collection filter(callable $callback)
	 */
	class EO_OfficeAccessRequest_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\OfficeAccessRequestTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\OfficeAccessRequestTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_OfficeAccessRequest_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest_Collection fetchCollection()
	 */
	class EO_OfficeAccessRequest_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest_Collection fetchCollection()
	 */
	class EO_OfficeAccessRequest_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\EO_OfficeAccessRequest_Collection wakeUpCollection($rows)
	 */
	class EO_OfficeAccessRequest_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Model\UserStatisticsHashTable:stafftrack/lib/Model/UserStatisticsHashTable.php */
namespace Bitrix\StaffTrack\Model {
	/**
	 * EO_UserStatisticsHash
	 * @see \Bitrix\StaffTrack\Model\UserStatisticsHashTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getUserId()
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash setUserId(\int|\Bitrix\Main\DB\SqlExpression $userId)
	 * @method bool hasUserId()
	 * @method bool isUserIdFilled()
	 * @method bool isUserIdChanged()
	 * @method \int remindActualUserId()
	 * @method \int requireUserId()
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash resetUserId()
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash unsetUserId()
	 * @method \int fillUserId()
	 * @method \string getHash()
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash setHash(\string|\Bitrix\Main\DB\SqlExpression $hash)
	 * @method bool hasHash()
	 * @method bool isHashFilled()
	 * @method bool isHashChanged()
	 * @method \string remindActualHash()
	 * @method \string requireHash()
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash resetHash()
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash unsetHash()
	 * @method \string fillHash()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash reset($fieldName)
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Model\EO_UserStatisticsHash wakeUp($data)
	 */
	class EO_UserStatisticsHash extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Model\UserStatisticsHashTable */
		static public $dataClass = '\Bitrix\StaffTrack\Model\UserStatisticsHashTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Model {
	/**
	 * EO_UserStatisticsHash_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getUserIdList()
	 * @method \int[] fillUserId()
	 * @method \string[] getHashList()
	 * @method \string[] fillHash()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Model\EO_UserStatisticsHash $object)
	 * @method bool has(\Bitrix\StaffTrack\Model\EO_UserStatisticsHash $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Model\EO_UserStatisticsHash $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Model\EO_UserStatisticsHash_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash_Collection merge(?\Bitrix\StaffTrack\Model\EO_UserStatisticsHash_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash_Collection filter(callable $callback)
	 */
	class EO_UserStatisticsHash_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Model\UserStatisticsHashTable */
		static public $dataClass = '\Bitrix\StaffTrack\Model\UserStatisticsHashTable';
	}
}
namespace Bitrix\StaffTrack\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_UserStatisticsHash_Result exec()
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash fetchObject()
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash_Collection fetchCollection()
	 */
	class EO_UserStatisticsHash_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash fetchObject()
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash_Collection fetchCollection()
	 */
	class EO_UserStatisticsHash_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Model\EO_UserStatisticsHash_Collection wakeUpCollection($rows)
	 */
	class EO_UserStatisticsHash_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Model\ShiftGeoTable:stafftrack/lib/Model/ShiftGeoTable.php */
namespace Bitrix\StaffTrack\Model {
	/**
	 * EO_ShiftGeo
	 * @see \Bitrix\StaffTrack\Model\ShiftGeoTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getShiftId()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo setShiftId(\int|\Bitrix\Main\DB\SqlExpression $shiftId)
	 * @method bool hasShiftId()
	 * @method bool isShiftIdFilled()
	 * @method bool isShiftIdChanged()
	 * @method \int remindActualShiftId()
	 * @method \int requireShiftId()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo resetShiftId()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo unsetShiftId()
	 * @method \int fillShiftId()
	 * @method \string getImageUrl()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo setImageUrl(\string|\Bitrix\Main\DB\SqlExpression $imageUrl)
	 * @method bool hasImageUrl()
	 * @method bool isImageUrlFilled()
	 * @method bool isImageUrlChanged()
	 * @method \string remindActualImageUrl()
	 * @method \string requireImageUrl()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo resetImageUrl()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo unsetImageUrl()
	 * @method \string fillImageUrl()
	 * @method \string getAddress()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo setAddress(\string|\Bitrix\Main\DB\SqlExpression $address)
	 * @method bool hasAddress()
	 * @method bool isAddressFilled()
	 * @method bool isAddressChanged()
	 * @method \string remindActualAddress()
	 * @method \string requireAddress()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo resetAddress()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo unsetAddress()
	 * @method \string fillAddress()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo reset($fieldName)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Model\EO_ShiftGeo wakeUp($data)
	 */
	class EO_ShiftGeo extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Model\ShiftGeoTable */
		static public $dataClass = '\Bitrix\StaffTrack\Model\ShiftGeoTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Model {
	/**
	 * EO_ShiftGeo_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getShiftIdList()
	 * @method \int[] fillShiftId()
	 * @method \string[] getImageUrlList()
	 * @method \string[] fillImageUrl()
	 * @method \string[] getAddressList()
	 * @method \string[] fillAddress()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Model\EO_ShiftGeo $object)
	 * @method bool has(\Bitrix\StaffTrack\Model\EO_ShiftGeo $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Model\EO_ShiftGeo $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Model\EO_ShiftGeo_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo_Collection merge(?\Bitrix\StaffTrack\Model\EO_ShiftGeo_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo_Collection filter(callable $callback)
	 */
	class EO_ShiftGeo_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Model\ShiftGeoTable */
		static public $dataClass = '\Bitrix\StaffTrack\Model\ShiftGeoTable';
	}
}
namespace Bitrix\StaffTrack\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_ShiftGeo_Result exec()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo fetchObject()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo_Collection fetchCollection()
	 */
	class EO_ShiftGeo_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo fetchObject()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo_Collection fetchCollection()
	 */
	class EO_ShiftGeo_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo_Collection wakeUpCollection($rows)
	 */
	class EO_ShiftGeo_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Model\ShiftMessageTable:stafftrack/lib/Model/ShiftMessageTable.php */
namespace Bitrix\StaffTrack\Model {
	/**
	 * EO_ShiftMessage
	 * @see \Bitrix\StaffTrack\Model\ShiftMessageTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getShiftId()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage setShiftId(\int|\Bitrix\Main\DB\SqlExpression $shiftId)
	 * @method bool hasShiftId()
	 * @method bool isShiftIdFilled()
	 * @method bool isShiftIdChanged()
	 * @method \int remindActualShiftId()
	 * @method \int requireShiftId()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage resetShiftId()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage unsetShiftId()
	 * @method \int fillShiftId()
	 * @method \int getMessageId()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage setMessageId(\int|\Bitrix\Main\DB\SqlExpression $messageId)
	 * @method bool hasMessageId()
	 * @method bool isMessageIdFilled()
	 * @method bool isMessageIdChanged()
	 * @method \int remindActualMessageId()
	 * @method \int requireMessageId()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage resetMessageId()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage unsetMessageId()
	 * @method \int fillMessageId()
	 * @method \Bitrix\StaffTrack\Model\Shift getShift()
	 * @method \Bitrix\StaffTrack\Model\Shift remindActualShift()
	 * @method \Bitrix\StaffTrack\Model\Shift requireShift()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage setShift(\Bitrix\StaffTrack\Model\Shift $object)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage resetShift()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage unsetShift()
	 * @method bool hasShift()
	 * @method bool isShiftFilled()
	 * @method bool isShiftChanged()
	 * @method \Bitrix\StaffTrack\Model\Shift fillShift()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage reset($fieldName)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Model\EO_ShiftMessage wakeUp($data)
	 */
	class EO_ShiftMessage extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Model\ShiftMessageTable */
		static public $dataClass = '\Bitrix\StaffTrack\Model\ShiftMessageTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Model {
	/**
	 * ShiftMessageCollection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getShiftIdList()
	 * @method \int[] fillShiftId()
	 * @method \int[] getMessageIdList()
	 * @method \int[] fillMessageId()
	 * @method \Bitrix\StaffTrack\Model\Shift[] getShiftList()
	 * @method \Bitrix\StaffTrack\Model\ShiftMessageCollection getShiftCollection()
	 * @method \Bitrix\StaffTrack\Model\ShiftCollection fillShift()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Model\EO_ShiftMessage $object)
	 * @method bool has(\Bitrix\StaffTrack\Model\EO_ShiftMessage $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Model\EO_ShiftMessage $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Model\ShiftMessageCollection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Model\ShiftMessageCollection merge(?\Bitrix\StaffTrack\Model\ShiftMessageCollection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Model\ShiftMessageCollection filter(callable $callback)
	 */
	class EO_ShiftMessage_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Model\ShiftMessageTable */
		static public $dataClass = '\Bitrix\StaffTrack\Model\ShiftMessageTable';
	}
}
namespace Bitrix\StaffTrack\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_ShiftMessage_Result exec()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage fetchObject()
	 * @method \Bitrix\StaffTrack\Model\ShiftMessageCollection fetchCollection()
	 */
	class EO_ShiftMessage_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage fetchObject()
	 * @method \Bitrix\StaffTrack\Model\ShiftMessageCollection fetchCollection()
	 */
	class EO_ShiftMessage_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Model\ShiftMessageCollection createCollection()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftMessage wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Model\ShiftMessageCollection wakeUpCollection($rows)
	 */
	class EO_ShiftMessage_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Model\ShiftCancellationTable:stafftrack/lib/Model/ShiftCancellationTable.php */
namespace Bitrix\StaffTrack\Model {
	/**
	 * EO_ShiftCancellation
	 * @see \Bitrix\StaffTrack\Model\ShiftCancellationTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getShiftId()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation setShiftId(\int|\Bitrix\Main\DB\SqlExpression $shiftId)
	 * @method bool hasShiftId()
	 * @method bool isShiftIdFilled()
	 * @method bool isShiftIdChanged()
	 * @method \int remindActualShiftId()
	 * @method \int requireShiftId()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation resetShiftId()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation unsetShiftId()
	 * @method \int fillShiftId()
	 * @method \string getReason()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation setReason(\string|\Bitrix\Main\DB\SqlExpression $reason)
	 * @method bool hasReason()
	 * @method bool isReasonFilled()
	 * @method bool isReasonChanged()
	 * @method \string remindActualReason()
	 * @method \string requireReason()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation resetReason()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation unsetReason()
	 * @method \string fillReason()
	 * @method \Bitrix\Main\Type\DateTime getDateCancel()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation setDateCancel(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateCancel)
	 * @method bool hasDateCancel()
	 * @method bool isDateCancelFilled()
	 * @method bool isDateCancelChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateCancel()
	 * @method \Bitrix\Main\Type\DateTime requireDateCancel()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation resetDateCancel()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation unsetDateCancel()
	 * @method \Bitrix\Main\Type\DateTime fillDateCancel()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation reset($fieldName)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Model\EO_ShiftCancellation wakeUp($data)
	 */
	class EO_ShiftCancellation extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Model\ShiftCancellationTable */
		static public $dataClass = '\Bitrix\StaffTrack\Model\ShiftCancellationTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Model {
	/**
	 * EO_ShiftCancellation_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getShiftIdList()
	 * @method \int[] fillShiftId()
	 * @method \string[] getReasonList()
	 * @method \string[] fillReason()
	 * @method \Bitrix\Main\Type\DateTime[] getDateCancelList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateCancel()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Model\EO_ShiftCancellation $object)
	 * @method bool has(\Bitrix\StaffTrack\Model\EO_ShiftCancellation $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Model\EO_ShiftCancellation $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Model\EO_ShiftCancellation_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation_Collection merge(?\Bitrix\StaffTrack\Model\EO_ShiftCancellation_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation_Collection filter(callable $callback)
	 */
	class EO_ShiftCancellation_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Model\ShiftCancellationTable */
		static public $dataClass = '\Bitrix\StaffTrack\Model\ShiftCancellationTable';
	}
}
namespace Bitrix\StaffTrack\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_ShiftCancellation_Result exec()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation fetchObject()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation_Collection fetchCollection()
	 */
	class EO_ShiftCancellation_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation fetchObject()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation_Collection fetchCollection()
	 */
	class EO_ShiftCancellation_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation_Collection wakeUpCollection($rows)
	 */
	class EO_ShiftCancellation_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Model\OptionTable:stafftrack/lib/Model/OptionTable.php */
namespace Bitrix\StaffTrack\Model {
	/**
	 * Option
	 * @see \Bitrix\StaffTrack\Model\OptionTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Model\Option setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getUserId()
	 * @method \Bitrix\StaffTrack\Model\Option setUserId(\int|\Bitrix\Main\DB\SqlExpression $userId)
	 * @method bool hasUserId()
	 * @method bool isUserIdFilled()
	 * @method bool isUserIdChanged()
	 * @method \int remindActualUserId()
	 * @method \int requireUserId()
	 * @method \Bitrix\StaffTrack\Model\Option resetUserId()
	 * @method \Bitrix\StaffTrack\Model\Option unsetUserId()
	 * @method \int fillUserId()
	 * @method \string getName()
	 * @method \Bitrix\StaffTrack\Model\Option setName(\string|\Bitrix\Main\DB\SqlExpression $name)
	 * @method bool hasName()
	 * @method bool isNameFilled()
	 * @method bool isNameChanged()
	 * @method \string remindActualName()
	 * @method \string requireName()
	 * @method \Bitrix\StaffTrack\Model\Option resetName()
	 * @method \Bitrix\StaffTrack\Model\Option unsetName()
	 * @method \string fillName()
	 * @method \string getValue()
	 * @method \Bitrix\StaffTrack\Model\Option setValue(\string|\Bitrix\Main\DB\SqlExpression $value)
	 * @method bool hasValue()
	 * @method bool isValueFilled()
	 * @method bool isValueChanged()
	 * @method \string remindActualValue()
	 * @method \string requireValue()
	 * @method \Bitrix\StaffTrack\Model\Option resetValue()
	 * @method \Bitrix\StaffTrack\Model\Option unsetValue()
	 * @method \string fillValue()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Model\Option set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Model\Option reset($fieldName)
	 * @method \Bitrix\StaffTrack\Model\Option unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Model\Option wakeUp($data)
	 */
	class EO_Option extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Model\OptionTable */
		static public $dataClass = '\Bitrix\StaffTrack\Model\OptionTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Model {
	/**
	 * EO_Option_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getUserIdList()
	 * @method \int[] fillUserId()
	 * @method \string[] getNameList()
	 * @method \string[] fillName()
	 * @method \string[] getValueList()
	 * @method \string[] fillValue()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Model\Option $object)
	 * @method bool has(\Bitrix\StaffTrack\Model\Option $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Model\Option getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Model\Option[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Model\Option $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Model\EO_Option_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Model\Option current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Model\EO_Option_Collection merge(?\Bitrix\StaffTrack\Model\EO_Option_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Model\Option|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Model\EO_Option_Collection filter(callable $callback)
	 */
	class EO_Option_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Model\OptionTable */
		static public $dataClass = '\Bitrix\StaffTrack\Model\OptionTable';
	}
}
namespace Bitrix\StaffTrack\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_Option_Result exec()
	 * @method \Bitrix\StaffTrack\Model\Option fetchObject()
	 * @method \Bitrix\StaffTrack\Model\EO_Option_Collection fetchCollection()
	 */
	class EO_Option_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Model\Option fetchObject()
	 * @method \Bitrix\StaffTrack\Model\EO_Option_Collection fetchCollection()
	 */
	class EO_Option_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Model\Option createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Model\EO_Option_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Model\Option wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Model\EO_Option_Collection wakeUpCollection($rows)
	 */
	class EO_Option_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Model\ShiftTable:stafftrack/lib/Model/ShiftTable.php */
namespace Bitrix\StaffTrack\Model {
	/**
	 * Shift
	 * @see \Bitrix\StaffTrack\Model\ShiftTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Model\Shift setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getUserId()
	 * @method \Bitrix\StaffTrack\Model\Shift setUserId(\int|\Bitrix\Main\DB\SqlExpression $userId)
	 * @method bool hasUserId()
	 * @method bool isUserIdFilled()
	 * @method bool isUserIdChanged()
	 * @method \int remindActualUserId()
	 * @method \int requireUserId()
	 * @method \Bitrix\StaffTrack\Model\Shift resetUserId()
	 * @method \Bitrix\StaffTrack\Model\Shift unsetUserId()
	 * @method \int fillUserId()
	 * @method \Bitrix\Main\Type\Date getShiftDate()
	 * @method \Bitrix\StaffTrack\Model\Shift setShiftDate(\Bitrix\Main\Type\Date|\Bitrix\Main\DB\SqlExpression $shiftDate)
	 * @method bool hasShiftDate()
	 * @method bool isShiftDateFilled()
	 * @method bool isShiftDateChanged()
	 * @method \Bitrix\Main\Type\Date remindActualShiftDate()
	 * @method \Bitrix\Main\Type\Date requireShiftDate()
	 * @method \Bitrix\StaffTrack\Model\Shift resetShiftDate()
	 * @method \Bitrix\StaffTrack\Model\Shift unsetShiftDate()
	 * @method \Bitrix\Main\Type\Date fillShiftDate()
	 * @method \Bitrix\Main\Type\DateTime getDateCreate()
	 * @method \Bitrix\StaffTrack\Model\Shift setDateCreate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateCreate)
	 * @method bool hasDateCreate()
	 * @method bool isDateCreateFilled()
	 * @method bool isDateCreateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateCreate()
	 * @method \Bitrix\Main\Type\DateTime requireDateCreate()
	 * @method \Bitrix\StaffTrack\Model\Shift resetDateCreate()
	 * @method \Bitrix\StaffTrack\Model\Shift unsetDateCreate()
	 * @method \Bitrix\Main\Type\DateTime fillDateCreate()
	 * @method \int getStatus()
	 * @method \Bitrix\StaffTrack\Model\Shift setStatus(\int|\Bitrix\Main\DB\SqlExpression $status)
	 * @method bool hasStatus()
	 * @method bool isStatusFilled()
	 * @method bool isStatusChanged()
	 * @method \int remindActualStatus()
	 * @method \int requireStatus()
	 * @method \Bitrix\StaffTrack\Model\Shift resetStatus()
	 * @method \Bitrix\StaffTrack\Model\Shift unsetStatus()
	 * @method \int fillStatus()
	 * @method \string getLocation()
	 * @method \Bitrix\StaffTrack\Model\Shift setLocation(\string|\Bitrix\Main\DB\SqlExpression $location)
	 * @method bool hasLocation()
	 * @method bool isLocationFilled()
	 * @method bool isLocationChanged()
	 * @method \string remindActualLocation()
	 * @method \string requireLocation()
	 * @method \Bitrix\StaffTrack\Model\Shift resetLocation()
	 * @method \Bitrix\StaffTrack\Model\Shift unsetLocation()
	 * @method \string fillLocation()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo getGeo()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo remindActualGeo()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo requireGeo()
	 * @method \Bitrix\StaffTrack\Model\Shift setGeo(\Bitrix\StaffTrack\Model\EO_ShiftGeo $object)
	 * @method \Bitrix\StaffTrack\Model\Shift resetGeo()
	 * @method \Bitrix\StaffTrack\Model\Shift unsetGeo()
	 * @method bool hasGeo()
	 * @method bool isGeoFilled()
	 * @method bool isGeoChanged()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo fillGeo()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation getCancellation()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation remindActualCancellation()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation requireCancellation()
	 * @method \Bitrix\StaffTrack\Model\Shift setCancellation(\Bitrix\StaffTrack\Model\EO_ShiftCancellation $object)
	 * @method \Bitrix\StaffTrack\Model\Shift resetCancellation()
	 * @method \Bitrix\StaffTrack\Model\Shift unsetCancellation()
	 * @method bool hasCancellation()
	 * @method bool isCancellationFilled()
	 * @method bool isCancellationChanged()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation fillCancellation()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo getGeoInner()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo remindActualGeoInner()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo requireGeoInner()
	 * @method \Bitrix\StaffTrack\Model\Shift setGeoInner(\Bitrix\StaffTrack\Model\EO_ShiftGeo $object)
	 * @method \Bitrix\StaffTrack\Model\Shift resetGeoInner()
	 * @method \Bitrix\StaffTrack\Model\Shift unsetGeoInner()
	 * @method bool hasGeoInner()
	 * @method bool isGeoInnerFilled()
	 * @method bool isGeoInnerChanged()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo fillGeoInner()
	 * @method \Bitrix\StaffTrack\Model\ShiftMessageCollection getMessages()
	 * @method \Bitrix\StaffTrack\Model\ShiftMessageCollection requireMessages()
	 * @method \Bitrix\StaffTrack\Model\ShiftMessageCollection fillMessages()
	 * @method bool hasMessages()
	 * @method bool isMessagesFilled()
	 * @method bool isMessagesChanged()
	 * @method void addToMessages(\Bitrix\StaffTrack\Model\EO_ShiftMessage $shiftMessage)
	 * @method void removeFromMessages(\Bitrix\StaffTrack\Model\EO_ShiftMessage $shiftMessage)
	 * @method void removeAllMessages()
	 * @method \Bitrix\StaffTrack\Model\Shift resetMessages()
	 * @method \Bitrix\StaffTrack\Model\Shift unsetMessages()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Model\Shift set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Model\Shift reset($fieldName)
	 * @method \Bitrix\StaffTrack\Model\Shift unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Model\Shift wakeUp($data)
	 */
	class EO_Shift extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Model\ShiftTable */
		static public $dataClass = '\Bitrix\StaffTrack\Model\ShiftTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Model {
	/**
	 * ShiftCollection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getUserIdList()
	 * @method \int[] fillUserId()
	 * @method \Bitrix\Main\Type\Date[] getShiftDateList()
	 * @method \Bitrix\Main\Type\Date[] fillShiftDate()
	 * @method \Bitrix\Main\Type\DateTime[] getDateCreateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateCreate()
	 * @method \int[] getStatusList()
	 * @method \int[] fillStatus()
	 * @method \string[] getLocationList()
	 * @method \string[] fillLocation()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo[] getGeoList()
	 * @method \Bitrix\StaffTrack\Model\ShiftCollection getGeoCollection()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo_Collection fillGeo()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation[] getCancellationList()
	 * @method \Bitrix\StaffTrack\Model\ShiftCollection getCancellationCollection()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftCancellation_Collection fillCancellation()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo[] getGeoInnerList()
	 * @method \Bitrix\StaffTrack\Model\ShiftCollection getGeoInnerCollection()
	 * @method \Bitrix\StaffTrack\Model\EO_ShiftGeo_Collection fillGeoInner()
	 * @method \Bitrix\StaffTrack\Model\ShiftMessageCollection[] getMessagesList()
	 * @method \Bitrix\StaffTrack\Model\ShiftMessageCollection getMessagesCollection()
	 * @method \Bitrix\StaffTrack\Model\ShiftMessageCollection fillMessages()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Model\Shift $object)
	 * @method bool has(\Bitrix\StaffTrack\Model\Shift $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Model\Shift getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Model\Shift[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Model\Shift $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Model\ShiftCollection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Model\Shift current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Model\ShiftCollection merge(?\Bitrix\StaffTrack\Model\ShiftCollection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Model\Shift|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Model\ShiftCollection filter(callable $callback)
	 */
	class EO_Shift_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Model\ShiftTable */
		static public $dataClass = '\Bitrix\StaffTrack\Model\ShiftTable';
	}
}
namespace Bitrix\StaffTrack\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_Shift_Result exec()
	 * @method \Bitrix\StaffTrack\Model\Shift fetchObject()
	 * @method \Bitrix\StaffTrack\Model\ShiftCollection fetchCollection()
	 */
	class EO_Shift_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Model\Shift fetchObject()
	 * @method \Bitrix\StaffTrack\Model\ShiftCollection fetchCollection()
	 */
	class EO_Shift_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Model\Shift createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Model\ShiftCollection createCollection()
	 * @method \Bitrix\StaffTrack\Model\Shift wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Model\ShiftCollection wakeUpCollection($rows)
	 */
	class EO_Shift_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Model\CounterTable:stafftrack/lib/Model/CounterTable.php */
namespace Bitrix\StaffTrack\Model {
	/**
	 * Counter
	 * @see \Bitrix\StaffTrack\Model\CounterTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Model\Counter setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getUserId()
	 * @method \Bitrix\StaffTrack\Model\Counter setUserId(\int|\Bitrix\Main\DB\SqlExpression $userId)
	 * @method bool hasUserId()
	 * @method bool isUserIdFilled()
	 * @method bool isUserIdChanged()
	 * @method \int remindActualUserId()
	 * @method \int requireUserId()
	 * @method \Bitrix\StaffTrack\Model\Counter resetUserId()
	 * @method \Bitrix\StaffTrack\Model\Counter unsetUserId()
	 * @method \int fillUserId()
	 * @method \int getMuteStatus()
	 * @method \Bitrix\StaffTrack\Model\Counter setMuteStatus(\int|\Bitrix\Main\DB\SqlExpression $muteStatus)
	 * @method bool hasMuteStatus()
	 * @method bool isMuteStatusFilled()
	 * @method bool isMuteStatusChanged()
	 * @method \int remindActualMuteStatus()
	 * @method \int requireMuteStatus()
	 * @method \Bitrix\StaffTrack\Model\Counter resetMuteStatus()
	 * @method \Bitrix\StaffTrack\Model\Counter unsetMuteStatus()
	 * @method \int fillMuteStatus()
	 * @method \Bitrix\Main\Type\DateTime getMuteUntil()
	 * @method \Bitrix\StaffTrack\Model\Counter setMuteUntil(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $muteUntil)
	 * @method bool hasMuteUntil()
	 * @method bool isMuteUntilFilled()
	 * @method bool isMuteUntilChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualMuteUntil()
	 * @method \Bitrix\Main\Type\DateTime requireMuteUntil()
	 * @method \Bitrix\StaffTrack\Model\Counter resetMuteUntil()
	 * @method \Bitrix\StaffTrack\Model\Counter unsetMuteUntil()
	 * @method \Bitrix\Main\Type\DateTime fillMuteUntil()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Model\Counter set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Model\Counter reset($fieldName)
	 * @method \Bitrix\StaffTrack\Model\Counter unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Model\Counter wakeUp($data)
	 */
	class EO_Counter extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Model\CounterTable */
		static public $dataClass = '\Bitrix\StaffTrack\Model\CounterTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Model {
	/**
	 * EO_Counter_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getUserIdList()
	 * @method \int[] fillUserId()
	 * @method \int[] getMuteStatusList()
	 * @method \int[] fillMuteStatus()
	 * @method \Bitrix\Main\Type\DateTime[] getMuteUntilList()
	 * @method \Bitrix\Main\Type\DateTime[] fillMuteUntil()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Model\Counter $object)
	 * @method bool has(\Bitrix\StaffTrack\Model\Counter $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Model\Counter getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Model\Counter[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Model\Counter $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Model\EO_Counter_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Model\Counter current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Model\EO_Counter_Collection merge(?\Bitrix\StaffTrack\Model\EO_Counter_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Model\Counter|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Model\EO_Counter_Collection filter(callable $callback)
	 */
	class EO_Counter_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Model\CounterTable */
		static public $dataClass = '\Bitrix\StaffTrack\Model\CounterTable';
	}
}
namespace Bitrix\StaffTrack\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_Counter_Result exec()
	 * @method \Bitrix\StaffTrack\Model\Counter fetchObject()
	 * @method \Bitrix\StaffTrack\Model\EO_Counter_Collection fetchCollection()
	 */
	class EO_Counter_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Model\Counter fetchObject()
	 * @method \Bitrix\StaffTrack\Model\EO_Counter_Collection fetchCollection()
	 */
	class EO_Counter_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Model\Counter createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Model\EO_Counter_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Model\Counter wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Model\EO_Counter_Collection wakeUpCollection($rows)
	 */
	class EO_Counter_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Model\HandledChatTable:stafftrack/lib/Model/HandledChatTable.php */
namespace Bitrix\StaffTrack\Model {
	/**
	 * EO_HandledChat
	 * @see \Bitrix\StaffTrack\Model\HandledChatTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getChatId()
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat setChatId(\int|\Bitrix\Main\DB\SqlExpression $chatId)
	 * @method bool hasChatId()
	 * @method bool isChatIdFilled()
	 * @method bool isChatIdChanged()
	 * @method \int remindActualChatId()
	 * @method \int requireChatId()
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat resetChatId()
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat unsetChatId()
	 * @method \int fillChatId()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @property-read array $primary
	 * @property-read int $state @see \Bitrix\Main\ORM\Objectify\State
	 * @property-read \Bitrix\Main\Type\Dictionary $customData
	 * @property \Bitrix\Main\Authentication\Context $authContext
	 * @method mixed get($fieldName)
	 * @method mixed remindActual($fieldName)
	 * @method mixed require($fieldName)
	 * @method bool has($fieldName)
	 * @method bool isFilled($fieldName)
	 * @method bool isChanged($fieldName)
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat reset($fieldName)
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Model\EO_HandledChat wakeUp($data)
	 */
	class EO_HandledChat extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Model\HandledChatTable */
		static public $dataClass = '\Bitrix\StaffTrack\Model\HandledChatTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Model {
	/**
	 * EO_HandledChat_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getChatIdList()
	 * @method \int[] fillChatId()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Model\EO_HandledChat $object)
	 * @method bool has(\Bitrix\StaffTrack\Model\EO_HandledChat $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Model\EO_HandledChat $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Model\EO_HandledChat_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat_Collection merge(?\Bitrix\StaffTrack\Model\EO_HandledChat_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat_Collection filter(callable $callback)
	 */
	class EO_HandledChat_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Model\HandledChatTable */
		static public $dataClass = '\Bitrix\StaffTrack\Model\HandledChatTable';
	}
}
namespace Bitrix\StaffTrack\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_HandledChat_Result exec()
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat fetchObject()
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat_Collection fetchCollection()
	 */
	class EO_HandledChat_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat fetchObject()
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat_Collection fetchCollection()
	 */
	class EO_HandledChat_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Model\EO_HandledChat_Collection wakeUpCollection($rows)
	 */
	class EO_HandledChat_Entity extends \Bitrix\Main\ORM\Entity {}
}