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
	 * @method \int getSource()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn setSource(\int|\Bitrix\Main\DB\SqlExpression $source)
	 * @method bool hasSource()
	 * @method bool isSourceFilled()
	 * @method bool isSourceChanged()
	 * @method \int remindActualSource()
	 * @method \int requireSource()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn resetSource()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn unsetSource()
	 * @method \int fillSource()
	 * @method \boolean getDivergent()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn setDivergent(\boolean|\Bitrix\Main\DB\SqlExpression $divergent)
	 * @method bool hasDivergent()
	 * @method bool isDivergentFilled()
	 * @method bool isDivergentChanged()
	 * @method \boolean remindActualDivergent()
	 * @method \boolean requireDivergent()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn resetDivergent()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn unsetDivergent()
	 * @method \boolean fillDivergent()
	 * @method null|\string getOfficeId()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn setOfficeId(null|\string|\Bitrix\Main\DB\SqlExpression $officeId)
	 * @method bool hasOfficeId()
	 * @method bool isOfficeIdFilled()
	 * @method bool isOfficeIdChanged()
	 * @method null|\string remindActualOfficeId()
	 * @method null|\string requireOfficeId()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn resetOfficeId()
	 * @method \Bitrix\StaffTrack\Internal\Model\CheckIn unsetOfficeId()
	 * @method null|\string fillOfficeId()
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
	 * @method \int[] getSourceList()
	 * @method \int[] fillSource()
	 * @method \boolean[] getDivergentList()
	 * @method \boolean[] fillDivergent()
	 * @method null|\string[] getOfficeIdList()
	 * @method null|\string[] fillOfficeId()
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
	 * @method null|array getNetworks()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office setNetworks(null|array|\Bitrix\Main\DB\SqlExpression $networks)
	 * @method bool hasNetworks()
	 * @method bool isNetworksFilled()
	 * @method bool isNetworksChanged()
	 * @method null|array remindActualNetworks()
	 * @method null|array requireNetworks()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office resetNetworks()
	 * @method \Bitrix\StaffTrack\Internal\Model\Office unsetNetworks()
	 * @method null|array fillNetworks()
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
	 * @method null|array[] getNetworksList()
	 * @method null|array[] fillNetworks()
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
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\VisitTable:stafftrack/lib/Internal/Model/Delivery/VisitTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Visit
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\VisitTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getDealId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setDealId(\int|\Bitrix\Main\DB\SqlExpression $dealId)
	 * @method bool hasDealId()
	 * @method bool isDealIdFilled()
	 * @method bool isDealIdChanged()
	 * @method \int remindActualDealId()
	 * @method \int requireDealId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetDealId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetDealId()
	 * @method \int fillDealId()
	 * @method null|\int getActivityId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setActivityId(null|\int|\Bitrix\Main\DB\SqlExpression $activityId)
	 * @method bool hasActivityId()
	 * @method bool isActivityIdFilled()
	 * @method bool isActivityIdChanged()
	 * @method null|\int remindActualActivityId()
	 * @method null|\int requireActivityId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetActivityId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetActivityId()
	 * @method null|\int fillActivityId()
	 * @method \string getState()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setState(\string|\Bitrix\Main\DB\SqlExpression $state)
	 * @method bool hasState()
	 * @method bool isStateFilled()
	 * @method bool isStateChanged()
	 * @method \string remindActualState()
	 * @method \string requireState()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetState()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetState()
	 * @method \string fillState()
	 * @method \string getIsActivityDeleted()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setIsActivityDeleted(\string|\Bitrix\Main\DB\SqlExpression $isActivityDeleted)
	 * @method bool hasIsActivityDeleted()
	 * @method bool isIsActivityDeletedFilled()
	 * @method bool isIsActivityDeletedChanged()
	 * @method \string remindActualIsActivityDeleted()
	 * @method \string requireIsActivityDeleted()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetIsActivityDeleted()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetIsActivityDeleted()
	 * @method \string fillIsActivityDeleted()
	 * @method \Bitrix\Main\Type\Date getVisitDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setVisitDate(\Bitrix\Main\Type\Date|\Bitrix\Main\DB\SqlExpression $visitDate)
	 * @method bool hasVisitDate()
	 * @method bool isVisitDateFilled()
	 * @method bool isVisitDateChanged()
	 * @method \Bitrix\Main\Type\Date remindActualVisitDate()
	 * @method \Bitrix\Main\Type\Date requireVisitDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetVisitDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetVisitDate()
	 * @method \Bitrix\Main\Type\Date fillVisitDate()
	 * @method null|\int getWindowFrom()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setWindowFrom(null|\int|\Bitrix\Main\DB\SqlExpression $windowFrom)
	 * @method bool hasWindowFrom()
	 * @method bool isWindowFromFilled()
	 * @method bool isWindowFromChanged()
	 * @method null|\int remindActualWindowFrom()
	 * @method null|\int requireWindowFrom()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetWindowFrom()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetWindowFrom()
	 * @method null|\int fillWindowFrom()
	 * @method null|\int getWindowTo()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setWindowTo(null|\int|\Bitrix\Main\DB\SqlExpression $windowTo)
	 * @method bool hasWindowTo()
	 * @method bool isWindowToFilled()
	 * @method bool isWindowToChanged()
	 * @method null|\int remindActualWindowTo()
	 * @method null|\int requireWindowTo()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetWindowTo()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetWindowTo()
	 * @method null|\int fillWindowTo()
	 * @method \string getAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setAddress(\string|\Bitrix\Main\DB\SqlExpression $address)
	 * @method bool hasAddress()
	 * @method bool isAddressFilled()
	 * @method bool isAddressChanged()
	 * @method \string remindActualAddress()
	 * @method \string requireAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetAddress()
	 * @method \string fillAddress()
	 * @method null|\float getLatitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setLatitude(null|\float|\Bitrix\Main\DB\SqlExpression $latitude)
	 * @method bool hasLatitude()
	 * @method bool isLatitudeFilled()
	 * @method bool isLatitudeChanged()
	 * @method null|\float remindActualLatitude()
	 * @method null|\float requireLatitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetLatitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetLatitude()
	 * @method null|\float fillLatitude()
	 * @method null|\float getLongitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setLongitude(null|\float|\Bitrix\Main\DB\SqlExpression $longitude)
	 * @method bool hasLongitude()
	 * @method bool isLongitudeFilled()
	 * @method bool isLongitudeChanged()
	 * @method null|\float remindActualLongitude()
	 * @method null|\float requireLongitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetLongitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetLongitude()
	 * @method null|\float fillLongitude()
	 * @method \string getClientType()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setClientType(\string|\Bitrix\Main\DB\SqlExpression $clientType)
	 * @method bool hasClientType()
	 * @method bool isClientTypeFilled()
	 * @method bool isClientTypeChanged()
	 * @method \string remindActualClientType()
	 * @method \string requireClientType()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetClientType()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetClientType()
	 * @method \string fillClientType()
	 * @method \int getClientId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setClientId(\int|\Bitrix\Main\DB\SqlExpression $clientId)
	 * @method bool hasClientId()
	 * @method bool isClientIdFilled()
	 * @method bool isClientIdChanged()
	 * @method \int remindActualClientId()
	 * @method \int requireClientId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetClientId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetClientId()
	 * @method \int fillClientId()
	 * @method null|\string getComment()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setComment(null|\string|\Bitrix\Main\DB\SqlExpression $comment)
	 * @method bool hasComment()
	 * @method bool isCommentFilled()
	 * @method bool isCommentChanged()
	 * @method null|\string remindActualComment()
	 * @method null|\string requireComment()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetComment()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetComment()
	 * @method null|\string fillComment()
	 * @method null|\string getDeliveryStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setDeliveryStatus(null|\string|\Bitrix\Main\DB\SqlExpression $deliveryStatus)
	 * @method bool hasDeliveryStatus()
	 * @method bool isDeliveryStatusFilled()
	 * @method bool isDeliveryStatusChanged()
	 * @method null|\string remindActualDeliveryStatus()
	 * @method null|\string requireDeliveryStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetDeliveryStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetDeliveryStatus()
	 * @method null|\string fillDeliveryStatus()
	 * @method null|\string getDeliveryReason()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setDeliveryReason(null|\string|\Bitrix\Main\DB\SqlExpression $deliveryReason)
	 * @method bool hasDeliveryReason()
	 * @method bool isDeliveryReasonFilled()
	 * @method bool isDeliveryReasonChanged()
	 * @method null|\string remindActualDeliveryReason()
	 * @method null|\string requireDeliveryReason()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetDeliveryReason()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetDeliveryReason()
	 * @method null|\string fillDeliveryReason()
	 * @method null|\string getResultSource()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setResultSource(null|\string|\Bitrix\Main\DB\SqlExpression $resultSource)
	 * @method bool hasResultSource()
	 * @method bool isResultSourceFilled()
	 * @method bool isResultSourceChanged()
	 * @method null|\string remindActualResultSource()
	 * @method null|\string requireResultSource()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetResultSource()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetResultSource()
	 * @method null|\string fillResultSource()
	 * @method \int getRevision()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setRevision(\int|\Bitrix\Main\DB\SqlExpression $revision)
	 * @method bool hasRevision()
	 * @method bool isRevisionFilled()
	 * @method bool isRevisionChanged()
	 * @method \int remindActualRevision()
	 * @method \int requireRevision()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetRevision()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetRevision()
	 * @method \int fillRevision()
	 * @method \int getCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setCreatedBy(\int|\Bitrix\Main\DB\SqlExpression $createdBy)
	 * @method bool hasCreatedBy()
	 * @method bool isCreatedByFilled()
	 * @method bool isCreatedByChanged()
	 * @method \int remindActualCreatedBy()
	 * @method \int requireCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetCreatedBy()
	 * @method \int fillCreatedBy()
	 * @method \Bitrix\Main\Type\DateTime getDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setDateCreate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateCreate)
	 * @method bool hasDateCreate()
	 * @method bool isDateCreateFilled()
	 * @method bool isDateCreateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateCreate()
	 * @method \Bitrix\Main\Type\DateTime requireDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetDateCreate()
	 * @method \Bitrix\Main\Type\DateTime fillDateCreate()
	 * @method null|\int getUpdatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setUpdatedBy(null|\int|\Bitrix\Main\DB\SqlExpression $updatedBy)
	 * @method bool hasUpdatedBy()
	 * @method bool isUpdatedByFilled()
	 * @method bool isUpdatedByChanged()
	 * @method null|\int remindActualUpdatedBy()
	 * @method null|\int requireUpdatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetUpdatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetUpdatedBy()
	 * @method null|\int fillUpdatedBy()
	 * @method null|\Bitrix\Main\Type\DateTime getDateUpdate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setDateUpdate(null|\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateUpdate)
	 * @method bool hasDateUpdate()
	 * @method bool isDateUpdateFilled()
	 * @method bool isDateUpdateChanged()
	 * @method null|\Bitrix\Main\Type\DateTime remindActualDateUpdate()
	 * @method null|\Bitrix\Main\Type\DateTime requireDateUpdate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetDateUpdate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetDateUpdate()
	 * @method null|\Bitrix\Main\Type\DateTime fillDateUpdate()
	 * @method null|\int getCancelledBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setCancelledBy(null|\int|\Bitrix\Main\DB\SqlExpression $cancelledBy)
	 * @method bool hasCancelledBy()
	 * @method bool isCancelledByFilled()
	 * @method bool isCancelledByChanged()
	 * @method null|\int remindActualCancelledBy()
	 * @method null|\int requireCancelledBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetCancelledBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetCancelledBy()
	 * @method null|\int fillCancelledBy()
	 * @method null|\Bitrix\Main\Type\DateTime getCancelledAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setCancelledAt(null|\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $cancelledAt)
	 * @method bool hasCancelledAt()
	 * @method bool isCancelledAtFilled()
	 * @method bool isCancelledAtChanged()
	 * @method null|\Bitrix\Main\Type\DateTime remindActualCancelledAt()
	 * @method null|\Bitrix\Main\Type\DateTime requireCancelledAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetCancelledAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetCancelledAt()
	 * @method null|\Bitrix\Main\Type\DateTime fillCancelledAt()
	 * @method null|\int getCancelNoticeTo()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit setCancelNoticeTo(null|\int|\Bitrix\Main\DB\SqlExpression $cancelNoticeTo)
	 * @method bool hasCancelNoticeTo()
	 * @method bool isCancelNoticeToFilled()
	 * @method bool isCancelNoticeToChanged()
	 * @method null|\int remindActualCancelNoticeTo()
	 * @method null|\int requireCancelNoticeTo()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit resetCancelNoticeTo()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unsetCancelNoticeTo()
	 * @method null|\int fillCancelNoticeTo()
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
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit wakeUp($data)
	 */
	class EO_Visit extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\VisitTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\VisitTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Visit_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getDealIdList()
	 * @method \int[] fillDealId()
	 * @method null|\int[] getActivityIdList()
	 * @method null|\int[] fillActivityId()
	 * @method \string[] getStateList()
	 * @method \string[] fillState()
	 * @method \string[] getIsActivityDeletedList()
	 * @method \string[] fillIsActivityDeleted()
	 * @method \Bitrix\Main\Type\Date[] getVisitDateList()
	 * @method \Bitrix\Main\Type\Date[] fillVisitDate()
	 * @method null|\int[] getWindowFromList()
	 * @method null|\int[] fillWindowFrom()
	 * @method null|\int[] getWindowToList()
	 * @method null|\int[] fillWindowTo()
	 * @method \string[] getAddressList()
	 * @method \string[] fillAddress()
	 * @method null|\float[] getLatitudeList()
	 * @method null|\float[] fillLatitude()
	 * @method null|\float[] getLongitudeList()
	 * @method null|\float[] fillLongitude()
	 * @method \string[] getClientTypeList()
	 * @method \string[] fillClientType()
	 * @method \int[] getClientIdList()
	 * @method \int[] fillClientId()
	 * @method null|\string[] getCommentList()
	 * @method null|\string[] fillComment()
	 * @method null|\string[] getDeliveryStatusList()
	 * @method null|\string[] fillDeliveryStatus()
	 * @method null|\string[] getDeliveryReasonList()
	 * @method null|\string[] fillDeliveryReason()
	 * @method null|\string[] getResultSourceList()
	 * @method null|\string[] fillResultSource()
	 * @method \int[] getRevisionList()
	 * @method \int[] fillRevision()
	 * @method \int[] getCreatedByList()
	 * @method \int[] fillCreatedBy()
	 * @method \Bitrix\Main\Type\DateTime[] getDateCreateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateCreate()
	 * @method null|\int[] getUpdatedByList()
	 * @method null|\int[] fillUpdatedBy()
	 * @method null|\Bitrix\Main\Type\DateTime[] getDateUpdateList()
	 * @method null|\Bitrix\Main\Type\DateTime[] fillDateUpdate()
	 * @method null|\int[] getCancelledByList()
	 * @method null|\int[] fillCancelledBy()
	 * @method null|\Bitrix\Main\Type\DateTime[] getCancelledAtList()
	 * @method null|\Bitrix\Main\Type\DateTime[] fillCancelledAt()
	 * @method null|\int[] getCancelNoticeToList()
	 * @method null|\int[] fillCancelNoticeTo()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit_Collection filter(callable $callback)
	 */
	class EO_Visit_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\VisitTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\VisitTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_Visit_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit_Collection fetchCollection()
	 */
	class EO_Visit_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit_Collection fetchCollection()
	 */
	class EO_Visit_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Visit_Collection wakeUpCollection($rows)
	 */
	class EO_Visit_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\FilterUserOptionTable:stafftrack/lib/Internal/Model/Delivery/FilterUserOptionTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_FilterUserOption
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\FilterUserOptionTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption setUserId(\int|\Bitrix\Main\DB\SqlExpression $userId)
	 * @method bool hasUserId()
	 * @method bool isUserIdFilled()
	 * @method bool isUserIdChanged()
	 * @method \int remindActualUserId()
	 * @method \int requireUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption resetUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption unsetUserId()
	 * @method \int fillUserId()
	 * @method \string getCategory()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption setCategory(\string|\Bitrix\Main\DB\SqlExpression $category)
	 * @method bool hasCategory()
	 * @method bool isCategoryFilled()
	 * @method bool isCategoryChanged()
	 * @method \string remindActualCategory()
	 * @method \string requireCategory()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption resetCategory()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption unsetCategory()
	 * @method \string fillCategory()
	 * @method \string getName()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption setName(\string|\Bitrix\Main\DB\SqlExpression $name)
	 * @method bool hasName()
	 * @method bool isNameFilled()
	 * @method bool isNameChanged()
	 * @method \string remindActualName()
	 * @method \string requireName()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption resetName()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption unsetName()
	 * @method \string fillName()
	 * @method \string getCommon()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption setCommon(\string|\Bitrix\Main\DB\SqlExpression $common)
	 * @method bool hasCommon()
	 * @method bool isCommonFilled()
	 * @method bool isCommonChanged()
	 * @method \string remindActualCommon()
	 * @method \string requireCommon()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption resetCommon()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption unsetCommon()
	 * @method \string fillCommon()
	 * @method null|\string getValue()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption setValue(null|\string|\Bitrix\Main\DB\SqlExpression $value)
	 * @method bool hasValue()
	 * @method bool isValueFilled()
	 * @method bool isValueChanged()
	 * @method null|\string remindActualValue()
	 * @method null|\string requireValue()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption resetValue()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption unsetValue()
	 * @method null|\string fillValue()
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
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption wakeUp($data)
	 */
	class EO_FilterUserOption extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\FilterUserOptionTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\FilterUserOptionTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_FilterUserOption_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getUserIdList()
	 * @method \int[] fillUserId()
	 * @method \string[] getCategoryList()
	 * @method \string[] fillCategory()
	 * @method \string[] getNameList()
	 * @method \string[] fillName()
	 * @method \string[] getCommonList()
	 * @method \string[] fillCommon()
	 * @method null|\string[] getValueList()
	 * @method null|\string[] fillValue()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption_Collection filter(callable $callback)
	 */
	class EO_FilterUserOption_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\FilterUserOptionTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\FilterUserOptionTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_FilterUserOption_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption_Collection fetchCollection()
	 */
	class EO_FilterUserOption_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption_Collection fetchCollection()
	 */
	class EO_FilterUserOption_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_FilterUserOption_Collection wakeUpCollection($rows)
	 */
	class EO_FilterUserOption_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\SheetTable:stafftrack/lib/Internal/Model/Delivery/SheetTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Sheet
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\SheetTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet setRunId(\int|\Bitrix\Main\DB\SqlExpression $runId)
	 * @method bool hasRunId()
	 * @method bool isRunIdFilled()
	 * @method bool isRunIdChanged()
	 * @method \int remindActualRunId()
	 * @method \int requireRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet resetRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet unsetRunId()
	 * @method \int fillRunId()
	 * @method \int getDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet setDriverId(\int|\Bitrix\Main\DB\SqlExpression $driverId)
	 * @method bool hasDriverId()
	 * @method bool isDriverIdFilled()
	 * @method bool isDriverIdChanged()
	 * @method \int remindActualDriverId()
	 * @method \int requireDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet resetDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet unsetDriverId()
	 * @method \int fillDriverId()
	 * @method \int getIssueId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet setIssueId(\int|\Bitrix\Main\DB\SqlExpression $issueId)
	 * @method bool hasIssueId()
	 * @method bool isIssueIdFilled()
	 * @method bool isIssueIdChanged()
	 * @method \int remindActualIssueId()
	 * @method \int requireIssueId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet resetIssueId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet unsetIssueId()
	 * @method \int fillIssueId()
	 * @method \int getPrintedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet setPrintedBy(\int|\Bitrix\Main\DB\SqlExpression $printedBy)
	 * @method bool hasPrintedBy()
	 * @method bool isPrintedByFilled()
	 * @method bool isPrintedByChanged()
	 * @method \int remindActualPrintedBy()
	 * @method \int requirePrintedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet resetPrintedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet unsetPrintedBy()
	 * @method \int fillPrintedBy()
	 * @method \Bitrix\Main\Type\DateTime getPrintedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet setPrintedAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $printedAt)
	 * @method bool hasPrintedAt()
	 * @method bool isPrintedAtFilled()
	 * @method bool isPrintedAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualPrintedAt()
	 * @method \Bitrix\Main\Type\DateTime requirePrintedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet resetPrintedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet unsetPrintedAt()
	 * @method \Bitrix\Main\Type\DateTime fillPrintedAt()
	 * @method \Bitrix\Main\Type\DateTime getLeftAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet setLeftAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $leftAt)
	 * @method bool hasLeftAt()
	 * @method bool isLeftAtFilled()
	 * @method bool isLeftAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualLeftAt()
	 * @method \Bitrix\Main\Type\DateTime requireLeftAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet resetLeftAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet unsetLeftAt()
	 * @method \Bitrix\Main\Type\DateTime fillLeftAt()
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
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet wakeUp($data)
	 */
	class EO_Sheet extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\SheetTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\SheetTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Sheet_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getRunIdList()
	 * @method \int[] fillRunId()
	 * @method \int[] getDriverIdList()
	 * @method \int[] fillDriverId()
	 * @method \int[] getIssueIdList()
	 * @method \int[] fillIssueId()
	 * @method \int[] getPrintedByList()
	 * @method \int[] fillPrintedBy()
	 * @method \Bitrix\Main\Type\DateTime[] getPrintedAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillPrintedAt()
	 * @method \Bitrix\Main\Type\DateTime[] getLeftAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillLeftAt()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet_Collection filter(callable $callback)
	 */
	class EO_Sheet_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\SheetTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\SheetTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_Sheet_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet_Collection fetchCollection()
	 */
	class EO_Sheet_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet_Collection fetchCollection()
	 */
	class EO_Sheet_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet_Collection wakeUpCollection($rows)
	 */
	class EO_Sheet_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\LegTable:stafftrack/lib/Internal/Model/Delivery/LegTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Leg
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\LegTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \string getProfile()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg setProfile(\string|\Bitrix\Main\DB\SqlExpression $profile)
	 * @method bool hasProfile()
	 * @method bool isProfileFilled()
	 * @method bool isProfileChanged()
	 * @method \string remindActualProfile()
	 * @method \string requireProfile()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg resetProfile()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg unsetProfile()
	 * @method \string fillProfile()
	 * @method \Bitrix\Main\Type\Date getRunDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg setRunDate(\Bitrix\Main\Type\Date|\Bitrix\Main\DB\SqlExpression $runDate)
	 * @method bool hasRunDate()
	 * @method bool isRunDateFilled()
	 * @method bool isRunDateChanged()
	 * @method \Bitrix\Main\Type\Date remindActualRunDate()
	 * @method \Bitrix\Main\Type\Date requireRunDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg resetRunDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg unsetRunDate()
	 * @method \Bitrix\Main\Type\Date fillRunDate()
	 * @method \string getFromKey()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg setFromKey(\string|\Bitrix\Main\DB\SqlExpression $fromKey)
	 * @method bool hasFromKey()
	 * @method bool isFromKeyFilled()
	 * @method bool isFromKeyChanged()
	 * @method \string remindActualFromKey()
	 * @method \string requireFromKey()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg resetFromKey()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg unsetFromKey()
	 * @method \string fillFromKey()
	 * @method \string getToKey()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg setToKey(\string|\Bitrix\Main\DB\SqlExpression $toKey)
	 * @method bool hasToKey()
	 * @method bool isToKeyFilled()
	 * @method bool isToKeyChanged()
	 * @method \string remindActualToKey()
	 * @method \string requireToKey()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg resetToKey()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg unsetToKey()
	 * @method \string fillToKey()
	 * @method \string getPolyline()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg setPolyline(\string|\Bitrix\Main\DB\SqlExpression $polyline)
	 * @method bool hasPolyline()
	 * @method bool isPolylineFilled()
	 * @method bool isPolylineChanged()
	 * @method \string remindActualPolyline()
	 * @method \string requirePolyline()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg resetPolyline()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg unsetPolyline()
	 * @method \string fillPolyline()
	 * @method \Bitrix\Main\Type\DateTime getDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg setDateCreate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateCreate)
	 * @method bool hasDateCreate()
	 * @method bool isDateCreateFilled()
	 * @method bool isDateCreateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateCreate()
	 * @method \Bitrix\Main\Type\DateTime requireDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg resetDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg unsetDateCreate()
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
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg wakeUp($data)
	 */
	class EO_Leg extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\LegTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\LegTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Leg_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \string[] getProfileList()
	 * @method \string[] fillProfile()
	 * @method \Bitrix\Main\Type\Date[] getRunDateList()
	 * @method \Bitrix\Main\Type\Date[] fillRunDate()
	 * @method \string[] getFromKeyList()
	 * @method \string[] fillFromKey()
	 * @method \string[] getToKeyList()
	 * @method \string[] fillToKey()
	 * @method \string[] getPolylineList()
	 * @method \string[] fillPolyline()
	 * @method \Bitrix\Main\Type\DateTime[] getDateCreateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateCreate()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg_Collection filter(callable $callback)
	 */
	class EO_Leg_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\LegTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\LegTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_Leg_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg_Collection fetchCollection()
	 */
	class EO_Leg_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg_Collection fetchCollection()
	 */
	class EO_Leg_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg_Collection wakeUpCollection($rows)
	 */
	class EO_Leg_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\DriverTable:stafftrack/lib/Internal/Model/Delivery/DriverTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Driver
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\DriverTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver setUserId(\int|\Bitrix\Main\DB\SqlExpression $userId)
	 * @method bool hasUserId()
	 * @method bool isUserIdFilled()
	 * @method bool isUserIdChanged()
	 * @method \int remindActualUserId()
	 * @method \int requireUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver resetUserId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver unsetUserId()
	 * @method \int fillUserId()
	 * @method \string getColor()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver setColor(\string|\Bitrix\Main\DB\SqlExpression $color)
	 * @method bool hasColor()
	 * @method bool isColorFilled()
	 * @method bool isColorChanged()
	 * @method \string remindActualColor()
	 * @method \string requireColor()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver resetColor()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver unsetColor()
	 * @method \string fillColor()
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
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver wakeUp($data)
	 */
	class EO_Driver extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\DriverTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\DriverTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Driver_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getUserIdList()
	 * @method \int[] fillUserId()
	 * @method \string[] getColorList()
	 * @method \string[] fillColor()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver_Collection filter(callable $callback)
	 */
	class EO_Driver_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\DriverTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\DriverTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_Driver_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver_Collection fetchCollection()
	 */
	class EO_Driver_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver_Collection fetchCollection()
	 */
	class EO_Driver_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver_Collection wakeUpCollection($rows)
	 */
	class EO_Driver_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\MatrixTable:stafftrack/lib/Internal/Model/Delivery/MatrixTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Matrix
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\MatrixTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \string getProfile()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix setProfile(\string|\Bitrix\Main\DB\SqlExpression $profile)
	 * @method bool hasProfile()
	 * @method bool isProfileFilled()
	 * @method bool isProfileChanged()
	 * @method \string remindActualProfile()
	 * @method \string requireProfile()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix resetProfile()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix unsetProfile()
	 * @method \string fillProfile()
	 * @method \Bitrix\Main\Type\Date getRunDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix setRunDate(\Bitrix\Main\Type\Date|\Bitrix\Main\DB\SqlExpression $runDate)
	 * @method bool hasRunDate()
	 * @method bool isRunDateFilled()
	 * @method bool isRunDateChanged()
	 * @method \Bitrix\Main\Type\Date remindActualRunDate()
	 * @method \Bitrix\Main\Type\Date requireRunDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix resetRunDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix unsetRunDate()
	 * @method \Bitrix\Main\Type\Date fillRunDate()
	 * @method \string getPlaces()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix setPlaces(\string|\Bitrix\Main\DB\SqlExpression $places)
	 * @method bool hasPlaces()
	 * @method bool isPlacesFilled()
	 * @method bool isPlacesChanged()
	 * @method \string remindActualPlaces()
	 * @method \string requirePlaces()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix resetPlaces()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix unsetPlaces()
	 * @method \string fillPlaces()
	 * @method \string getSeconds()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix setSeconds(\string|\Bitrix\Main\DB\SqlExpression $seconds)
	 * @method bool hasSeconds()
	 * @method bool isSecondsFilled()
	 * @method bool isSecondsChanged()
	 * @method \string remindActualSeconds()
	 * @method \string requireSeconds()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix resetSeconds()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix unsetSeconds()
	 * @method \string fillSeconds()
	 * @method \string getMeters()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix setMeters(\string|\Bitrix\Main\DB\SqlExpression $meters)
	 * @method bool hasMeters()
	 * @method bool isMetersFilled()
	 * @method bool isMetersChanged()
	 * @method \string remindActualMeters()
	 * @method \string requireMeters()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix resetMeters()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix unsetMeters()
	 * @method \string fillMeters()
	 * @method \string getStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix setStatus(\string|\Bitrix\Main\DB\SqlExpression $status)
	 * @method bool hasStatus()
	 * @method bool isStatusFilled()
	 * @method bool isStatusChanged()
	 * @method \string remindActualStatus()
	 * @method \string requireStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix resetStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix unsetStatus()
	 * @method \string fillStatus()
	 * @method null|\Bitrix\Main\Type\DateTime getRetryUntil()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix setRetryUntil(null|\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $retryUntil)
	 * @method bool hasRetryUntil()
	 * @method bool isRetryUntilFilled()
	 * @method bool isRetryUntilChanged()
	 * @method null|\Bitrix\Main\Type\DateTime remindActualRetryUntil()
	 * @method null|\Bitrix\Main\Type\DateTime requireRetryUntil()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix resetRetryUntil()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix unsetRetryUntil()
	 * @method null|\Bitrix\Main\Type\DateTime fillRetryUntil()
	 * @method \Bitrix\Main\Type\DateTime getDateUpdate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix setDateUpdate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateUpdate)
	 * @method bool hasDateUpdate()
	 * @method bool isDateUpdateFilled()
	 * @method bool isDateUpdateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateUpdate()
	 * @method \Bitrix\Main\Type\DateTime requireDateUpdate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix resetDateUpdate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix unsetDateUpdate()
	 * @method \Bitrix\Main\Type\DateTime fillDateUpdate()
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
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix wakeUp($data)
	 */
	class EO_Matrix extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\MatrixTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\MatrixTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Matrix_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \string[] getProfileList()
	 * @method \string[] fillProfile()
	 * @method \Bitrix\Main\Type\Date[] getRunDateList()
	 * @method \Bitrix\Main\Type\Date[] fillRunDate()
	 * @method \string[] getPlacesList()
	 * @method \string[] fillPlaces()
	 * @method \string[] getSecondsList()
	 * @method \string[] fillSeconds()
	 * @method \string[] getMetersList()
	 * @method \string[] fillMeters()
	 * @method \string[] getStatusList()
	 * @method \string[] fillStatus()
	 * @method null|\Bitrix\Main\Type\DateTime[] getRetryUntilList()
	 * @method null|\Bitrix\Main\Type\DateTime[] fillRetryUntil()
	 * @method \Bitrix\Main\Type\DateTime[] getDateUpdateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateUpdate()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix_Collection filter(callable $callback)
	 */
	class EO_Matrix_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\MatrixTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\MatrixTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_Matrix_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix_Collection fetchCollection()
	 */
	class EO_Matrix_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix_Collection fetchCollection()
	 */
	class EO_Matrix_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix_Collection wakeUpCollection($rows)
	 */
	class EO_Matrix_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\VisitEventTable:stafftrack/lib/Internal/Model/Delivery/VisitEventTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_VisitEvent
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\VisitEventTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent setVisitId(\int|\Bitrix\Main\DB\SqlExpression $visitId)
	 * @method bool hasVisitId()
	 * @method bool isVisitIdFilled()
	 * @method bool isVisitIdChanged()
	 * @method \int remindActualVisitId()
	 * @method \int requireVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent resetVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent unsetVisitId()
	 * @method \int fillVisitId()
	 * @method \string getType()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent setType(\string|\Bitrix\Main\DB\SqlExpression $type)
	 * @method bool hasType()
	 * @method bool isTypeFilled()
	 * @method bool isTypeChanged()
	 * @method \string remindActualType()
	 * @method \string requireType()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent resetType()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent unsetType()
	 * @method \string fillType()
	 * @method \string getData()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent setData(\string|\Bitrix\Main\DB\SqlExpression $data)
	 * @method bool hasData()
	 * @method bool isDataFilled()
	 * @method bool isDataChanged()
	 * @method \string remindActualData()
	 * @method \string requireData()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent resetData()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent unsetData()
	 * @method \string fillData()
	 * @method \int getAuthorId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent setAuthorId(\int|\Bitrix\Main\DB\SqlExpression $authorId)
	 * @method bool hasAuthorId()
	 * @method bool isAuthorIdFilled()
	 * @method bool isAuthorIdChanged()
	 * @method \int remindActualAuthorId()
	 * @method \int requireAuthorId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent resetAuthorId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent unsetAuthorId()
	 * @method \int fillAuthorId()
	 * @method \Bitrix\Main\Type\DateTime getDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent setDateCreate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateCreate)
	 * @method bool hasDateCreate()
	 * @method bool isDateCreateFilled()
	 * @method bool isDateCreateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateCreate()
	 * @method \Bitrix\Main\Type\DateTime requireDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent resetDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent unsetDateCreate()
	 * @method \Bitrix\Main\Type\DateTime fillDateCreate()
	 * @method \int getAttempts()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent setAttempts(\int|\Bitrix\Main\DB\SqlExpression $attempts)
	 * @method bool hasAttempts()
	 * @method bool isAttemptsFilled()
	 * @method bool isAttemptsChanged()
	 * @method \int remindActualAttempts()
	 * @method \int requireAttempts()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent resetAttempts()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent unsetAttempts()
	 * @method \int fillAttempts()
	 * @method \string getIsSent()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent setIsSent(\string|\Bitrix\Main\DB\SqlExpression $isSent)
	 * @method bool hasIsSent()
	 * @method bool isIsSentFilled()
	 * @method bool isIsSentChanged()
	 * @method \string remindActualIsSent()
	 * @method \string requireIsSent()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent resetIsSent()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent unsetIsSent()
	 * @method \string fillIsSent()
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
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent wakeUp($data)
	 */
	class EO_VisitEvent extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\VisitEventTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\VisitEventTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_VisitEvent_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getVisitIdList()
	 * @method \int[] fillVisitId()
	 * @method \string[] getTypeList()
	 * @method \string[] fillType()
	 * @method \string[] getDataList()
	 * @method \string[] fillData()
	 * @method \int[] getAuthorIdList()
	 * @method \int[] fillAuthorId()
	 * @method \Bitrix\Main\Type\DateTime[] getDateCreateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateCreate()
	 * @method \int[] getAttemptsList()
	 * @method \int[] fillAttempts()
	 * @method \string[] getIsSentList()
	 * @method \string[] fillIsSent()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent_Collection filter(callable $callback)
	 */
	class EO_VisitEvent_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\VisitEventTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\VisitEventTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_VisitEvent_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent_Collection fetchCollection()
	 */
	class EO_VisitEvent_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent_Collection fetchCollection()
	 */
	class EO_VisitEvent_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitEvent_Collection wakeUpCollection($rows)
	 */
	class EO_VisitEvent_Entity extends \Bitrix\Main\ORM\Entity {}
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
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\BaseTable:stafftrack/lib/Internal/Model/Delivery/BaseTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Base
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\BaseTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \string getTitle()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base setTitle(\string|\Bitrix\Main\DB\SqlExpression $title)
	 * @method bool hasTitle()
	 * @method bool isTitleFilled()
	 * @method bool isTitleChanged()
	 * @method \string remindActualTitle()
	 * @method \string requireTitle()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base resetTitle()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base unsetTitle()
	 * @method \string fillTitle()
	 * @method null|\string getAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base setAddress(null|\string|\Bitrix\Main\DB\SqlExpression $address)
	 * @method bool hasAddress()
	 * @method bool isAddressFilled()
	 * @method bool isAddressChanged()
	 * @method null|\string remindActualAddress()
	 * @method null|\string requireAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base resetAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base unsetAddress()
	 * @method null|\string fillAddress()
	 * @method \float getLatitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base setLatitude(\float|\Bitrix\Main\DB\SqlExpression $latitude)
	 * @method bool hasLatitude()
	 * @method bool isLatitudeFilled()
	 * @method bool isLatitudeChanged()
	 * @method \float remindActualLatitude()
	 * @method \float requireLatitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base resetLatitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base unsetLatitude()
	 * @method \float fillLatitude()
	 * @method \float getLongitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base setLongitude(\float|\Bitrix\Main\DB\SqlExpression $longitude)
	 * @method bool hasLongitude()
	 * @method bool isLongitudeFilled()
	 * @method bool isLongitudeChanged()
	 * @method \float remindActualLongitude()
	 * @method \float requireLongitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base resetLongitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base unsetLongitude()
	 * @method \float fillLongitude()
	 * @method \string getMode()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base setMode(\string|\Bitrix\Main\DB\SqlExpression $mode)
	 * @method bool hasMode()
	 * @method bool isModeFilled()
	 * @method bool isModeChanged()
	 * @method \string remindActualMode()
	 * @method \string requireMode()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base resetMode()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base unsetMode()
	 * @method \string fillMode()
	 * @method \int getCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base setCreatedBy(\int|\Bitrix\Main\DB\SqlExpression $createdBy)
	 * @method bool hasCreatedBy()
	 * @method bool isCreatedByFilled()
	 * @method bool isCreatedByChanged()
	 * @method \int remindActualCreatedBy()
	 * @method \int requireCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base resetCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base unsetCreatedBy()
	 * @method \int fillCreatedBy()
	 * @method \Bitrix\Main\Type\DateTime getDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base setDateCreate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateCreate)
	 * @method bool hasDateCreate()
	 * @method bool isDateCreateFilled()
	 * @method bool isDateCreateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateCreate()
	 * @method \Bitrix\Main\Type\DateTime requireDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base resetDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base unsetDateCreate()
	 * @method \Bitrix\Main\Type\DateTime fillDateCreate()
	 * @method null|\Bitrix\Main\Type\DateTime getDateUpdate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base setDateUpdate(null|\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateUpdate)
	 * @method bool hasDateUpdate()
	 * @method bool isDateUpdateFilled()
	 * @method bool isDateUpdateChanged()
	 * @method null|\Bitrix\Main\Type\DateTime remindActualDateUpdate()
	 * @method null|\Bitrix\Main\Type\DateTime requireDateUpdate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base resetDateUpdate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base unsetDateUpdate()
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
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base wakeUp($data)
	 */
	class EO_Base extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\BaseTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\BaseTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Base_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \string[] getTitleList()
	 * @method \string[] fillTitle()
	 * @method null|\string[] getAddressList()
	 * @method null|\string[] fillAddress()
	 * @method \float[] getLatitudeList()
	 * @method \float[] fillLatitude()
	 * @method \float[] getLongitudeList()
	 * @method \float[] fillLongitude()
	 * @method \string[] getModeList()
	 * @method \string[] fillMode()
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
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base_Collection filter(callable $callback)
	 */
	class EO_Base_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\BaseTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\BaseTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_Base_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base_Collection fetchCollection()
	 */
	class EO_Base_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base_Collection fetchCollection()
	 */
	class EO_Base_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base_Collection wakeUpCollection($rows)
	 */
	class EO_Base_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\OptimizationTable:stafftrack/lib/Internal/Model/Delivery/OptimizationTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Optimization
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\OptimizationTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \Bitrix\Main\Type\Date getRunDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization setRunDate(\Bitrix\Main\Type\Date|\Bitrix\Main\DB\SqlExpression $runDate)
	 * @method bool hasRunDate()
	 * @method bool isRunDateFilled()
	 * @method bool isRunDateChanged()
	 * @method \Bitrix\Main\Type\Date remindActualRunDate()
	 * @method \Bitrix\Main\Type\Date requireRunDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization resetRunDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization unsetRunDate()
	 * @method \Bitrix\Main\Type\Date fillRunDate()
	 * @method \int getDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization setDriverId(\int|\Bitrix\Main\DB\SqlExpression $driverId)
	 * @method bool hasDriverId()
	 * @method bool isDriverIdFilled()
	 * @method bool isDriverIdChanged()
	 * @method \int remindActualDriverId()
	 * @method \int requireDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization resetDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization unsetDriverId()
	 * @method \int fillDriverId()
	 * @method \int getAuthorId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization setAuthorId(\int|\Bitrix\Main\DB\SqlExpression $authorId)
	 * @method bool hasAuthorId()
	 * @method bool isAuthorIdFilled()
	 * @method bool isAuthorIdChanged()
	 * @method \int remindActualAuthorId()
	 * @method \int requireAuthorId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization resetAuthorId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization unsetAuthorId()
	 * @method \int fillAuthorId()
	 * @method \Bitrix\Main\Type\DateTime getStartedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization setStartedAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $startedAt)
	 * @method bool hasStartedAt()
	 * @method bool isStartedAtFilled()
	 * @method bool isStartedAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualStartedAt()
	 * @method \Bitrix\Main\Type\DateTime requireStartedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization resetStartedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization unsetStartedAt()
	 * @method \Bitrix\Main\Type\DateTime fillStartedAt()
	 * @method \string getStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization setStatus(\string|\Bitrix\Main\DB\SqlExpression $status)
	 * @method bool hasStatus()
	 * @method bool isStatusFilled()
	 * @method bool isStatusChanged()
	 * @method \string remindActualStatus()
	 * @method \string requireStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization resetStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization unsetStatus()
	 * @method \string fillStatus()
	 * @method \string getFingerprint()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization setFingerprint(\string|\Bitrix\Main\DB\SqlExpression $fingerprint)
	 * @method bool hasFingerprint()
	 * @method bool isFingerprintFilled()
	 * @method bool isFingerprintChanged()
	 * @method \string remindActualFingerprint()
	 * @method \string requireFingerprint()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization resetFingerprint()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization unsetFingerprint()
	 * @method \string fillFingerprint()
	 * @method null|\string getPrevOrder()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization setPrevOrder(null|\string|\Bitrix\Main\DB\SqlExpression $prevOrder)
	 * @method bool hasPrevOrder()
	 * @method bool isPrevOrderFilled()
	 * @method bool isPrevOrderChanged()
	 * @method null|\string remindActualPrevOrder()
	 * @method null|\string requirePrevOrder()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization resetPrevOrder()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization unsetPrevOrder()
	 * @method null|\string fillPrevOrder()
	 * @method null|\string getNewOrder()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization setNewOrder(null|\string|\Bitrix\Main\DB\SqlExpression $newOrder)
	 * @method bool hasNewOrder()
	 * @method bool isNewOrderFilled()
	 * @method bool isNewOrderChanged()
	 * @method null|\string remindActualNewOrder()
	 * @method null|\string requireNewOrder()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization resetNewOrder()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization unsetNewOrder()
	 * @method null|\string fillNewOrder()
	 * @method null|\string getAppliedFingerprint()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization setAppliedFingerprint(null|\string|\Bitrix\Main\DB\SqlExpression $appliedFingerprint)
	 * @method bool hasAppliedFingerprint()
	 * @method bool isAppliedFingerprintFilled()
	 * @method bool isAppliedFingerprintChanged()
	 * @method null|\string remindActualAppliedFingerprint()
	 * @method null|\string requireAppliedFingerprint()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization resetAppliedFingerprint()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization unsetAppliedFingerprint()
	 * @method null|\string fillAppliedFingerprint()
	 * @method null|\string getSummary()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization setSummary(null|\string|\Bitrix\Main\DB\SqlExpression $summary)
	 * @method bool hasSummary()
	 * @method bool isSummaryFilled()
	 * @method bool isSummaryChanged()
	 * @method null|\string remindActualSummary()
	 * @method null|\string requireSummary()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization resetSummary()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization unsetSummary()
	 * @method null|\string fillSummary()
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
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization wakeUp($data)
	 */
	class EO_Optimization extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\OptimizationTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\OptimizationTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_Optimization_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \Bitrix\Main\Type\Date[] getRunDateList()
	 * @method \Bitrix\Main\Type\Date[] fillRunDate()
	 * @method \int[] getDriverIdList()
	 * @method \int[] fillDriverId()
	 * @method \int[] getAuthorIdList()
	 * @method \int[] fillAuthorId()
	 * @method \Bitrix\Main\Type\DateTime[] getStartedAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillStartedAt()
	 * @method \string[] getStatusList()
	 * @method \string[] fillStatus()
	 * @method \string[] getFingerprintList()
	 * @method \string[] fillFingerprint()
	 * @method null|\string[] getPrevOrderList()
	 * @method null|\string[] fillPrevOrder()
	 * @method null|\string[] getNewOrderList()
	 * @method null|\string[] fillNewOrder()
	 * @method null|\string[] getAppliedFingerprintList()
	 * @method null|\string[] fillAppliedFingerprint()
	 * @method null|\string[] getSummaryList()
	 * @method null|\string[] fillSummary()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization_Collection filter(callable $callback)
	 */
	class EO_Optimization_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\OptimizationTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\OptimizationTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_Optimization_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization_Collection fetchCollection()
	 */
	class EO_Optimization_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization_Collection fetchCollection()
	 */
	class EO_Optimization_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization_Collection wakeUpCollection($rows)
	 */
	class EO_Optimization_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\DriverDayOffTable:stafftrack/lib/Internal/Model/Delivery/DriverDayOffTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_DriverDayOff
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\DriverDayOffTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \Bitrix\Main\Type\Date getDeliveryDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff setDeliveryDate(\Bitrix\Main\Type\Date|\Bitrix\Main\DB\SqlExpression $deliveryDate)
	 * @method bool hasDeliveryDate()
	 * @method bool isDeliveryDateFilled()
	 * @method bool isDeliveryDateChanged()
	 * @method \Bitrix\Main\Type\Date remindActualDeliveryDate()
	 * @method \Bitrix\Main\Type\Date requireDeliveryDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff resetDeliveryDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff unsetDeliveryDate()
	 * @method \Bitrix\Main\Type\Date fillDeliveryDate()
	 * @method \int getDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff setDriverId(\int|\Bitrix\Main\DB\SqlExpression $driverId)
	 * @method bool hasDriverId()
	 * @method bool isDriverIdFilled()
	 * @method bool isDriverIdChanged()
	 * @method \int remindActualDriverId()
	 * @method \int requireDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff resetDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff unsetDriverId()
	 * @method \int fillDriverId()
	 * @method \int getCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff setCreatedBy(\int|\Bitrix\Main\DB\SqlExpression $createdBy)
	 * @method bool hasCreatedBy()
	 * @method bool isCreatedByFilled()
	 * @method bool isCreatedByChanged()
	 * @method \int remindActualCreatedBy()
	 * @method \int requireCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff resetCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff unsetCreatedBy()
	 * @method \int fillCreatedBy()
	 * @method \Bitrix\Main\Type\DateTime getDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff setDateCreate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateCreate)
	 * @method bool hasDateCreate()
	 * @method bool isDateCreateFilled()
	 * @method bool isDateCreateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateCreate()
	 * @method \Bitrix\Main\Type\DateTime requireDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff resetDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff unsetDateCreate()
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
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff wakeUp($data)
	 */
	class EO_DriverDayOff extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\DriverDayOffTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\DriverDayOffTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_DriverDayOff_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \Bitrix\Main\Type\Date[] getDeliveryDateList()
	 * @method \Bitrix\Main\Type\Date[] fillDeliveryDate()
	 * @method \int[] getDriverIdList()
	 * @method \int[] fillDriverId()
	 * @method \int[] getCreatedByList()
	 * @method \int[] fillCreatedBy()
	 * @method \Bitrix\Main\Type\DateTime[] getDateCreateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateCreate()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff_Collection filter(callable $callback)
	 */
	class EO_DriverDayOff_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\DriverDayOffTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\DriverDayOffTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_DriverDayOff_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff_Collection fetchCollection()
	 */
	class EO_DriverDayOff_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff_Collection fetchCollection()
	 */
	class EO_DriverDayOff_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff_Collection wakeUpCollection($rows)
	 */
	class EO_DriverDayOff_Entity extends \Bitrix\Main\ORM\Entity {}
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
	 * @method null|\int getBaseId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone setBaseId(null|\int|\Bitrix\Main\DB\SqlExpression $baseId)
	 * @method bool hasBaseId()
	 * @method bool isBaseIdFilled()
	 * @method bool isBaseIdChanged()
	 * @method null|\int remindActualBaseId()
	 * @method null|\int requireBaseId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone resetBaseId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone unsetBaseId()
	 * @method null|\int fillBaseId()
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
	 * @method null|\int[] getBaseIdList()
	 * @method null|\int[] fillBaseId()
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
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\RouteBaseTable:stafftrack/lib/Internal/Model/Delivery/RouteBaseTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_RouteBase
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\RouteBaseTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase setRunId(\int|\Bitrix\Main\DB\SqlExpression $runId)
	 * @method bool hasRunId()
	 * @method bool isRunIdFilled()
	 * @method bool isRunIdChanged()
	 * @method \int remindActualRunId()
	 * @method \int requireRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase resetRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase unsetRunId()
	 * @method \int fillRunId()
	 * @method \int getDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase setDriverId(\int|\Bitrix\Main\DB\SqlExpression $driverId)
	 * @method bool hasDriverId()
	 * @method bool isDriverIdFilled()
	 * @method bool isDriverIdChanged()
	 * @method \int remindActualDriverId()
	 * @method \int requireDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase resetDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase unsetDriverId()
	 * @method \int fillDriverId()
	 * @method \int getIssueId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase setIssueId(\int|\Bitrix\Main\DB\SqlExpression $issueId)
	 * @method bool hasIssueId()
	 * @method bool isIssueIdFilled()
	 * @method bool isIssueIdChanged()
	 * @method \int remindActualIssueId()
	 * @method \int requireIssueId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase resetIssueId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase unsetIssueId()
	 * @method \int fillIssueId()
	 * @method \string getKind()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase setKind(\string|\Bitrix\Main\DB\SqlExpression $kind)
	 * @method bool hasKind()
	 * @method bool isKindFilled()
	 * @method bool isKindChanged()
	 * @method \string remindActualKind()
	 * @method \string requireKind()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase resetKind()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase unsetKind()
	 * @method \string fillKind()
	 * @method \int getSort()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase setSort(\int|\Bitrix\Main\DB\SqlExpression $sort)
	 * @method bool hasSort()
	 * @method bool isSortFilled()
	 * @method bool isSortChanged()
	 * @method \int remindActualSort()
	 * @method \int requireSort()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase resetSort()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase unsetSort()
	 * @method \int fillSort()
	 * @method null|\int getBeforeStopId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase setBeforeStopId(null|\int|\Bitrix\Main\DB\SqlExpression $beforeStopId)
	 * @method bool hasBeforeStopId()
	 * @method bool isBeforeStopIdFilled()
	 * @method bool isBeforeStopIdChanged()
	 * @method null|\int remindActualBeforeStopId()
	 * @method null|\int requireBeforeStopId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase resetBeforeStopId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase unsetBeforeStopId()
	 * @method null|\int fillBeforeStopId()
	 * @method \int getBaseId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase setBaseId(\int|\Bitrix\Main\DB\SqlExpression $baseId)
	 * @method bool hasBaseId()
	 * @method bool isBaseIdFilled()
	 * @method bool isBaseIdChanged()
	 * @method \int remindActualBaseId()
	 * @method \int requireBaseId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase resetBaseId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase unsetBaseId()
	 * @method \int fillBaseId()
	 * @method \string getMode()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase setMode(\string|\Bitrix\Main\DB\SqlExpression $mode)
	 * @method bool hasMode()
	 * @method bool isModeFilled()
	 * @method bool isModeChanged()
	 * @method \string remindActualMode()
	 * @method \string requireMode()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase resetMode()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase unsetMode()
	 * @method \string fillMode()
	 * @method \string getTitle()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase setTitle(\string|\Bitrix\Main\DB\SqlExpression $title)
	 * @method bool hasTitle()
	 * @method bool isTitleFilled()
	 * @method bool isTitleChanged()
	 * @method \string remindActualTitle()
	 * @method \string requireTitle()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase resetTitle()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase unsetTitle()
	 * @method \string fillTitle()
	 * @method null|\string getAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase setAddress(null|\string|\Bitrix\Main\DB\SqlExpression $address)
	 * @method bool hasAddress()
	 * @method bool isAddressFilled()
	 * @method bool isAddressChanged()
	 * @method null|\string remindActualAddress()
	 * @method null|\string requireAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase resetAddress()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase unsetAddress()
	 * @method null|\string fillAddress()
	 * @method \float getLatitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase setLatitude(\float|\Bitrix\Main\DB\SqlExpression $latitude)
	 * @method bool hasLatitude()
	 * @method bool isLatitudeFilled()
	 * @method bool isLatitudeChanged()
	 * @method \float remindActualLatitude()
	 * @method \float requireLatitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase resetLatitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase unsetLatitude()
	 * @method \float fillLatitude()
	 * @method \float getLongitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase setLongitude(\float|\Bitrix\Main\DB\SqlExpression $longitude)
	 * @method bool hasLongitude()
	 * @method bool isLongitudeFilled()
	 * @method bool isLongitudeChanged()
	 * @method \float remindActualLongitude()
	 * @method \float requireLongitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase resetLongitude()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase unsetLongitude()
	 * @method \float fillLongitude()
	 * @method null|\int getPlanAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase setPlanAt(null|\int|\Bitrix\Main\DB\SqlExpression $planAt)
	 * @method bool hasPlanAt()
	 * @method bool isPlanAtFilled()
	 * @method bool isPlanAtChanged()
	 * @method null|\int remindActualPlanAt()
	 * @method null|\int requirePlanAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase resetPlanAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase unsetPlanAt()
	 * @method null|\int fillPlanAt()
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
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase wakeUp($data)
	 */
	class EO_RouteBase extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\RouteBaseTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\RouteBaseTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_RouteBase_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getRunIdList()
	 * @method \int[] fillRunId()
	 * @method \int[] getDriverIdList()
	 * @method \int[] fillDriverId()
	 * @method \int[] getIssueIdList()
	 * @method \int[] fillIssueId()
	 * @method \string[] getKindList()
	 * @method \string[] fillKind()
	 * @method \int[] getSortList()
	 * @method \int[] fillSort()
	 * @method null|\int[] getBeforeStopIdList()
	 * @method null|\int[] fillBeforeStopId()
	 * @method \int[] getBaseIdList()
	 * @method \int[] fillBaseId()
	 * @method \string[] getModeList()
	 * @method \string[] fillMode()
	 * @method \string[] getTitleList()
	 * @method \string[] fillTitle()
	 * @method null|\string[] getAddressList()
	 * @method null|\string[] fillAddress()
	 * @method \float[] getLatitudeList()
	 * @method \float[] fillLatitude()
	 * @method \float[] getLongitudeList()
	 * @method \float[] fillLongitude()
	 * @method null|\int[] getPlanAtList()
	 * @method null|\int[] fillPlanAt()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase_Collection filter(callable $callback)
	 */
	class EO_RouteBase_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\RouteBaseTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\RouteBaseTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_RouteBase_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase_Collection fetchCollection()
	 */
	class EO_RouteBase_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase_Collection fetchCollection()
	 */
	class EO_RouteBase_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase_Collection wakeUpCollection($rows)
	 */
	class EO_RouteBase_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\StopExclusionTable:stafftrack/lib/Internal/Model/Delivery/StopExclusionTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_StopExclusion
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\StopExclusionTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion setVisitId(\int|\Bitrix\Main\DB\SqlExpression $visitId)
	 * @method bool hasVisitId()
	 * @method bool isVisitIdFilled()
	 * @method bool isVisitIdChanged()
	 * @method \int remindActualVisitId()
	 * @method \int requireVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion resetVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion unsetVisitId()
	 * @method \int fillVisitId()
	 * @method \Bitrix\Main\Type\Date getDeliveryDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion setDeliveryDate(\Bitrix\Main\Type\Date|\Bitrix\Main\DB\SqlExpression $deliveryDate)
	 * @method bool hasDeliveryDate()
	 * @method bool isDeliveryDateFilled()
	 * @method bool isDeliveryDateChanged()
	 * @method \Bitrix\Main\Type\Date remindActualDeliveryDate()
	 * @method \Bitrix\Main\Type\Date requireDeliveryDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion resetDeliveryDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion unsetDeliveryDate()
	 * @method \Bitrix\Main\Type\Date fillDeliveryDate()
	 * @method \int getCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion setCreatedBy(\int|\Bitrix\Main\DB\SqlExpression $createdBy)
	 * @method bool hasCreatedBy()
	 * @method bool isCreatedByFilled()
	 * @method bool isCreatedByChanged()
	 * @method \int remindActualCreatedBy()
	 * @method \int requireCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion resetCreatedBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion unsetCreatedBy()
	 * @method \int fillCreatedBy()
	 * @method \Bitrix\Main\Type\DateTime getDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion setDateCreate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateCreate)
	 * @method bool hasDateCreate()
	 * @method bool isDateCreateFilled()
	 * @method bool isDateCreateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateCreate()
	 * @method \Bitrix\Main\Type\DateTime requireDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion resetDateCreate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion unsetDateCreate()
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
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion wakeUp($data)
	 */
	class EO_StopExclusion extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\StopExclusionTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\StopExclusionTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_StopExclusion_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getVisitIdList()
	 * @method \int[] fillVisitId()
	 * @method \Bitrix\Main\Type\Date[] getDeliveryDateList()
	 * @method \Bitrix\Main\Type\Date[] fillDeliveryDate()
	 * @method \int[] getCreatedByList()
	 * @method \int[] fillCreatedBy()
	 * @method \Bitrix\Main\Type\DateTime[] getDateCreateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateCreate()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion_Collection filter(callable $callback)
	 */
	class EO_StopExclusion_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\StopExclusionTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\StopExclusionTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_StopExclusion_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion_Collection fetchCollection()
	 */
	class EO_StopExclusion_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion_Collection fetchCollection()
	 */
	class EO_StopExclusion_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion_Collection wakeUpCollection($rows)
	 */
	class EO_StopExclusion_Entity extends \Bitrix\Main\ORM\Entity {}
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
	 * @method null|\int getVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setVisitId(null|\int|\Bitrix\Main\DB\SqlExpression $visitId)
	 * @method bool hasVisitId()
	 * @method bool isVisitIdFilled()
	 * @method bool isVisitIdChanged()
	 * @method null|\int remindActualVisitId()
	 * @method null|\int requireVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetVisitId()
	 * @method null|\int fillVisitId()
	 * @method null|\string getComment()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setComment(null|\string|\Bitrix\Main\DB\SqlExpression $comment)
	 * @method bool hasComment()
	 * @method bool isCommentFilled()
	 * @method bool isCommentChanged()
	 * @method null|\string remindActualComment()
	 * @method null|\string requireComment()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetComment()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetComment()
	 * @method null|\string fillComment()
	 * @method null|\int getSort()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setSort(null|\int|\Bitrix\Main\DB\SqlExpression $sort)
	 * @method bool hasSort()
	 * @method bool isSortFilled()
	 * @method bool isSortChanged()
	 * @method null|\int remindActualSort()
	 * @method null|\int requireSort()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetSort()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetSort()
	 * @method null|\int fillSort()
	 * @method null|\string getDeliveryStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setDeliveryStatus(null|\string|\Bitrix\Main\DB\SqlExpression $deliveryStatus)
	 * @method bool hasDeliveryStatus()
	 * @method bool isDeliveryStatusFilled()
	 * @method bool isDeliveryStatusChanged()
	 * @method null|\string remindActualDeliveryStatus()
	 * @method null|\string requireDeliveryStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetDeliveryStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetDeliveryStatus()
	 * @method null|\string fillDeliveryStatus()
	 * @method null|\int getIssuedNumber()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setIssuedNumber(null|\int|\Bitrix\Main\DB\SqlExpression $issuedNumber)
	 * @method bool hasIssuedNumber()
	 * @method bool isIssuedNumberFilled()
	 * @method bool isIssuedNumberChanged()
	 * @method null|\int remindActualIssuedNumber()
	 * @method null|\int requireIssuedNumber()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetIssuedNumber()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetIssuedNumber()
	 * @method null|\int fillIssuedNumber()
	 * @method null|\string getSheetMark()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setSheetMark(null|\string|\Bitrix\Main\DB\SqlExpression $sheetMark)
	 * @method bool hasSheetMark()
	 * @method bool isSheetMarkFilled()
	 * @method bool isSheetMarkChanged()
	 * @method null|\string remindActualSheetMark()
	 * @method null|\string requireSheetMark()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetSheetMark()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetSheetMark()
	 * @method null|\string fillSheetMark()
	 * @method null|\string getSortSource()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setSortSource(null|\string|\Bitrix\Main\DB\SqlExpression $sortSource)
	 * @method bool hasSortSource()
	 * @method bool isSortSourceFilled()
	 * @method bool isSortSourceChanged()
	 * @method null|\string remindActualSortSource()
	 * @method null|\string requireSortSource()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetSortSource()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetSortSource()
	 * @method null|\string fillSortSource()
	 * @method null|\int getReasonValue()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setReasonValue(null|\int|\Bitrix\Main\DB\SqlExpression $reasonValue)
	 * @method bool hasReasonValue()
	 * @method bool isReasonValueFilled()
	 * @method bool isReasonValueChanged()
	 * @method null|\int remindActualReasonValue()
	 * @method null|\int requireReasonValue()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetReasonValue()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetReasonValue()
	 * @method null|\int fillReasonValue()
	 * @method null|\int getDriverSetBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setDriverSetBy(null|\int|\Bitrix\Main\DB\SqlExpression $driverSetBy)
	 * @method bool hasDriverSetBy()
	 * @method bool isDriverSetByFilled()
	 * @method bool isDriverSetByChanged()
	 * @method null|\int remindActualDriverSetBy()
	 * @method null|\int requireDriverSetBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetDriverSetBy()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetDriverSetBy()
	 * @method null|\int fillDriverSetBy()
	 * @method null|\int getServiceMinutes()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setServiceMinutes(null|\int|\Bitrix\Main\DB\SqlExpression $serviceMinutes)
	 * @method bool hasServiceMinutes()
	 * @method bool isServiceMinutesFilled()
	 * @method bool isServiceMinutesChanged()
	 * @method null|\int remindActualServiceMinutes()
	 * @method null|\int requireServiceMinutes()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetServiceMinutes()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetServiceMinutes()
	 * @method null|\int fillServiceMinutes()
	 * @method null|\int getPlanArrival()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setPlanArrival(null|\int|\Bitrix\Main\DB\SqlExpression $planArrival)
	 * @method bool hasPlanArrival()
	 * @method bool isPlanArrivalFilled()
	 * @method bool isPlanArrivalChanged()
	 * @method null|\int remindActualPlanArrival()
	 * @method null|\int requirePlanArrival()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetPlanArrival()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetPlanArrival()
	 * @method null|\int fillPlanArrival()
	 * @method null|\int getPlanDeparture()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setPlanDeparture(null|\int|\Bitrix\Main\DB\SqlExpression $planDeparture)
	 * @method bool hasPlanDeparture()
	 * @method bool isPlanDepartureFilled()
	 * @method bool isPlanDepartureChanged()
	 * @method null|\int remindActualPlanDeparture()
	 * @method null|\int requirePlanDeparture()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetPlanDeparture()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetPlanDeparture()
	 * @method null|\int fillPlanDeparture()
	 * @method null|\string getPlanSource()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop setPlanSource(null|\string|\Bitrix\Main\DB\SqlExpression $planSource)
	 * @method bool hasPlanSource()
	 * @method bool isPlanSourceFilled()
	 * @method bool isPlanSourceChanged()
	 * @method null|\string remindActualPlanSource()
	 * @method null|\string requirePlanSource()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop resetPlanSource()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Stop unsetPlanSource()
	 * @method null|\string fillPlanSource()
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
	 * @method null|\int[] getVisitIdList()
	 * @method null|\int[] fillVisitId()
	 * @method null|\string[] getCommentList()
	 * @method null|\string[] fillComment()
	 * @method null|\int[] getSortList()
	 * @method null|\int[] fillSort()
	 * @method null|\string[] getDeliveryStatusList()
	 * @method null|\string[] fillDeliveryStatus()
	 * @method null|\int[] getIssuedNumberList()
	 * @method null|\int[] fillIssuedNumber()
	 * @method null|\string[] getSheetMarkList()
	 * @method null|\string[] fillSheetMark()
	 * @method null|\string[] getSortSourceList()
	 * @method null|\string[] fillSortSource()
	 * @method null|\int[] getReasonValueList()
	 * @method null|\int[] fillReasonValue()
	 * @method null|\int[] getDriverSetByList()
	 * @method null|\int[] fillDriverSetBy()
	 * @method null|\int[] getServiceMinutesList()
	 * @method null|\int[] fillServiceMinutes()
	 * @method null|\int[] getPlanArrivalList()
	 * @method null|\int[] fillPlanArrival()
	 * @method null|\int[] getPlanDepartureList()
	 * @method null|\int[] fillPlanDeparture()
	 * @method null|\string[] getPlanSourceList()
	 * @method null|\string[] fillPlanSource()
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
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\VisitProductTable:stafftrack/lib/Internal/Model/Delivery/VisitProductTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_VisitProduct
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\VisitProductTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct setVisitId(\int|\Bitrix\Main\DB\SqlExpression $visitId)
	 * @method bool hasVisitId()
	 * @method bool isVisitIdFilled()
	 * @method bool isVisitIdChanged()
	 * @method \int remindActualVisitId()
	 * @method \int requireVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct resetVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct unsetVisitId()
	 * @method \int fillVisitId()
	 * @method \int getProductRowId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct setProductRowId(\int|\Bitrix\Main\DB\SqlExpression $productRowId)
	 * @method bool hasProductRowId()
	 * @method bool isProductRowIdFilled()
	 * @method bool isProductRowIdChanged()
	 * @method \int remindActualProductRowId()
	 * @method \int requireProductRowId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct resetProductRowId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct unsetProductRowId()
	 * @method \int fillProductRowId()
	 * @method \int getProductId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct setProductId(\int|\Bitrix\Main\DB\SqlExpression $productId)
	 * @method bool hasProductId()
	 * @method bool isProductIdFilled()
	 * @method bool isProductIdChanged()
	 * @method \int remindActualProductId()
	 * @method \int requireProductId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct resetProductId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct unsetProductId()
	 * @method \int fillProductId()
	 * @method \string getProductName()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct setProductName(\string|\Bitrix\Main\DB\SqlExpression $productName)
	 * @method bool hasProductName()
	 * @method bool isProductNameFilled()
	 * @method bool isProductNameChanged()
	 * @method \string remindActualProductName()
	 * @method \string requireProductName()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct resetProductName()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct unsetProductName()
	 * @method \string fillProductName()
	 * @method null|\string getMeasureName()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct setMeasureName(null|\string|\Bitrix\Main\DB\SqlExpression $measureName)
	 * @method bool hasMeasureName()
	 * @method bool isMeasureNameFilled()
	 * @method bool isMeasureNameChanged()
	 * @method null|\string remindActualMeasureName()
	 * @method null|\string requireMeasureName()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct resetMeasureName()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct unsetMeasureName()
	 * @method null|\string fillMeasureName()
	 * @method \float getQuantity()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct setQuantity(\float|\Bitrix\Main\DB\SqlExpression $quantity)
	 * @method bool hasQuantity()
	 * @method bool isQuantityFilled()
	 * @method bool isQuantityChanged()
	 * @method \float remindActualQuantity()
	 * @method \float requireQuantity()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct resetQuantity()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct unsetQuantity()
	 * @method \float fillQuantity()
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
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct wakeUp($data)
	 */
	class EO_VisitProduct extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\VisitProductTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\VisitProductTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_VisitProduct_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getVisitIdList()
	 * @method \int[] fillVisitId()
	 * @method \int[] getProductRowIdList()
	 * @method \int[] fillProductRowId()
	 * @method \int[] getProductIdList()
	 * @method \int[] fillProductId()
	 * @method \string[] getProductNameList()
	 * @method \string[] fillProductName()
	 * @method null|\string[] getMeasureNameList()
	 * @method null|\string[] fillMeasureName()
	 * @method \float[] getQuantityList()
	 * @method \float[] fillQuantity()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct_Collection filter(callable $callback)
	 */
	class EO_VisitProduct_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\VisitProductTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\VisitProductTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_VisitProduct_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct_Collection fetchCollection()
	 */
	class EO_VisitProduct_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct_Collection fetchCollection()
	 */
	class EO_VisitProduct_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_VisitProduct_Collection wakeUpCollection($rows)
	 */
	class EO_VisitProduct_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\RouteFixTable:stafftrack/lib/Internal/Model/Delivery/RouteFixTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_RouteFix
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\RouteFixTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \string getProfile()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix setProfile(\string|\Bitrix\Main\DB\SqlExpression $profile)
	 * @method bool hasProfile()
	 * @method bool isProfileFilled()
	 * @method bool isProfileChanged()
	 * @method \string remindActualProfile()
	 * @method \string requireProfile()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix resetProfile()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix unsetProfile()
	 * @method \string fillProfile()
	 * @method null|\int getDayTo()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix setDayTo(null|\int|\Bitrix\Main\DB\SqlExpression $dayTo)
	 * @method bool hasDayTo()
	 * @method bool isDayToFilled()
	 * @method bool isDayToChanged()
	 * @method null|\int remindActualDayTo()
	 * @method null|\int requireDayTo()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix resetDayTo()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix unsetDayTo()
	 * @method null|\int fillDayTo()
	 * @method null|\string getTimeZone()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix setTimeZone(null|\string|\Bitrix\Main\DB\SqlExpression $timeZone)
	 * @method bool hasTimeZone()
	 * @method bool isTimeZoneFilled()
	 * @method bool isTimeZoneChanged()
	 * @method null|\string remindActualTimeZone()
	 * @method null|\string requireTimeZone()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix resetTimeZone()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix unsetTimeZone()
	 * @method null|\string fillTimeZone()
	 * @method \int getRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix setRunId(\int|\Bitrix\Main\DB\SqlExpression $runId)
	 * @method bool hasRunId()
	 * @method bool isRunIdFilled()
	 * @method bool isRunIdChanged()
	 * @method \int remindActualRunId()
	 * @method \int requireRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix resetRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix unsetRunId()
	 * @method \int fillRunId()
	 * @method \int getDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix setDriverId(\int|\Bitrix\Main\DB\SqlExpression $driverId)
	 * @method bool hasDriverId()
	 * @method bool isDriverIdFilled()
	 * @method bool isDriverIdChanged()
	 * @method \int remindActualDriverId()
	 * @method \int requireDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix resetDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix unsetDriverId()
	 * @method \int fillDriverId()
	 * @method null|\int getBaseId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix setBaseId(null|\int|\Bitrix\Main\DB\SqlExpression $baseId)
	 * @method bool hasBaseId()
	 * @method bool isBaseIdFilled()
	 * @method bool isBaseIdChanged()
	 * @method null|\int remindActualBaseId()
	 * @method null|\int requireBaseId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix resetBaseId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix unsetBaseId()
	 * @method null|\int fillBaseId()
	 * @method null|\int getStartAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix setStartAt(null|\int|\Bitrix\Main\DB\SqlExpression $startAt)
	 * @method bool hasStartAt()
	 * @method bool isStartAtFilled()
	 * @method bool isStartAtChanged()
	 * @method null|\int remindActualStartAt()
	 * @method null|\int requireStartAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix resetStartAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix unsetStartAt()
	 * @method null|\int fillStartAt()
	 * @method \int getEndAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix setEndAt(\int|\Bitrix\Main\DB\SqlExpression $endAt)
	 * @method bool hasEndAt()
	 * @method bool isEndAtFilled()
	 * @method bool isEndAtChanged()
	 * @method \int remindActualEndAt()
	 * @method \int requireEndAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix resetEndAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix unsetEndAt()
	 * @method \int fillEndAt()
	 * @method null|\int getDistanceM()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix setDistanceM(null|\int|\Bitrix\Main\DB\SqlExpression $distanceM)
	 * @method bool hasDistanceM()
	 * @method bool isDistanceMFilled()
	 * @method bool isDistanceMChanged()
	 * @method null|\int remindActualDistanceM()
	 * @method null|\int requireDistanceM()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix resetDistanceM()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix unsetDistanceM()
	 * @method null|\int fillDistanceM()
	 * @method \int getTravelSec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix setTravelSec(\int|\Bitrix\Main\DB\SqlExpression $travelSec)
	 * @method bool hasTravelSec()
	 * @method bool isTravelSecFilled()
	 * @method bool isTravelSecChanged()
	 * @method \int remindActualTravelSec()
	 * @method \int requireTravelSec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix resetTravelSec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix unsetTravelSec()
	 * @method \int fillTravelSec()
	 * @method \string getSource()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix setSource(\string|\Bitrix\Main\DB\SqlExpression $source)
	 * @method bool hasSource()
	 * @method bool isSourceFilled()
	 * @method bool isSourceChanged()
	 * @method \string remindActualSource()
	 * @method \string requireSource()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix resetSource()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix unsetSource()
	 * @method \string fillSource()
	 * @method \int getIssueId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix setIssueId(\int|\Bitrix\Main\DB\SqlExpression $issueId)
	 * @method bool hasIssueId()
	 * @method bool isIssueIdFilled()
	 * @method bool isIssueIdChanged()
	 * @method \int remindActualIssueId()
	 * @method \int requireIssueId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix resetIssueId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix unsetIssueId()
	 * @method \int fillIssueId()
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
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix wakeUp($data)
	 */
	class EO_RouteFix extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\RouteFixTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\RouteFixTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_RouteFix_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \string[] getProfileList()
	 * @method \string[] fillProfile()
	 * @method null|\int[] getDayToList()
	 * @method null|\int[] fillDayTo()
	 * @method null|\string[] getTimeZoneList()
	 * @method null|\string[] fillTimeZone()
	 * @method \int[] getRunIdList()
	 * @method \int[] fillRunId()
	 * @method \int[] getDriverIdList()
	 * @method \int[] fillDriverId()
	 * @method null|\int[] getBaseIdList()
	 * @method null|\int[] fillBaseId()
	 * @method null|\int[] getStartAtList()
	 * @method null|\int[] fillStartAt()
	 * @method \int[] getEndAtList()
	 * @method \int[] fillEndAt()
	 * @method null|\int[] getDistanceMList()
	 * @method null|\int[] fillDistanceM()
	 * @method \int[] getTravelSecList()
	 * @method \int[] fillTravelSec()
	 * @method \string[] getSourceList()
	 * @method \string[] fillSource()
	 * @method \int[] getIssueIdList()
	 * @method \int[] fillIssueId()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix_Collection filter(callable $callback)
	 */
	class EO_RouteFix_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\RouteFixTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\RouteFixTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_RouteFix_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix_Collection fetchCollection()
	 */
	class EO_RouteFix_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix_Collection fetchCollection()
	 */
	class EO_RouteFix_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix_Collection wakeUpCollection($rows)
	 */
	class EO_RouteFix_Entity extends \Bitrix\Main\ORM\Entity {}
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

/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorCorrectionTable:stafftrack/lib/Internal/Model/Delivery/ExecutorCorrectionTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_ExecutorCorrection
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorCorrectionTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getActorId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection setActorId(\int|\Bitrix\Main\DB\SqlExpression $actorId)
	 * @method bool hasActorId()
	 * @method bool isActorIdFilled()
	 * @method bool isActorIdChanged()
	 * @method \int remindActualActorId()
	 * @method \int requireActorId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection resetActorId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection unsetActorId()
	 * @method \int fillActorId()
	 * @method \string getRequestId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection setRequestId(\string|\Bitrix\Main\DB\SqlExpression $requestId)
	 * @method bool hasRequestId()
	 * @method bool isRequestIdFilled()
	 * @method bool isRequestIdChanged()
	 * @method \string remindActualRequestId()
	 * @method \string requireRequestId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection resetRequestId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection unsetRequestId()
	 * @method \string fillRequestId()
	 * @method \string getRequestHash()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection setRequestHash(\string|\Bitrix\Main\DB\SqlExpression $requestHash)
	 * @method bool hasRequestHash()
	 * @method bool isRequestHashFilled()
	 * @method bool isRequestHashChanged()
	 * @method \string remindActualRequestHash()
	 * @method \string requireRequestHash()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection resetRequestHash()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection unsetRequestHash()
	 * @method \string fillRequestHash()
	 * @method \int getVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection setVisitId(\int|\Bitrix\Main\DB\SqlExpression $visitId)
	 * @method bool hasVisitId()
	 * @method bool isVisitIdFilled()
	 * @method bool isVisitIdChanged()
	 * @method \int remindActualVisitId()
	 * @method \int requireVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection resetVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection unsetVisitId()
	 * @method \int fillVisitId()
	 * @method \string getPreviousStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection setPreviousStatus(\string|\Bitrix\Main\DB\SqlExpression $previousStatus)
	 * @method bool hasPreviousStatus()
	 * @method bool isPreviousStatusFilled()
	 * @method bool isPreviousStatusChanged()
	 * @method \string remindActualPreviousStatus()
	 * @method \string requirePreviousStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection resetPreviousStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection unsetPreviousStatus()
	 * @method \string fillPreviousStatus()
	 * @method null|\string getPreviousReason()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection setPreviousReason(null|\string|\Bitrix\Main\DB\SqlExpression $previousReason)
	 * @method bool hasPreviousReason()
	 * @method bool isPreviousReasonFilled()
	 * @method bool isPreviousReasonChanged()
	 * @method null|\string remindActualPreviousReason()
	 * @method null|\string requirePreviousReason()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection resetPreviousReason()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection unsetPreviousReason()
	 * @method null|\string fillPreviousReason()
	 * @method null|\string getPreviousReasonText()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection setPreviousReasonText(null|\string|\Bitrix\Main\DB\SqlExpression $previousReasonText)
	 * @method bool hasPreviousReasonText()
	 * @method bool isPreviousReasonTextFilled()
	 * @method bool isPreviousReasonTextChanged()
	 * @method null|\string remindActualPreviousReasonText()
	 * @method null|\string requirePreviousReasonText()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection resetPreviousReasonText()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection unsetPreviousReasonText()
	 * @method null|\string fillPreviousReasonText()
	 * @method \int getExecutorRevision()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection setExecutorRevision(\int|\Bitrix\Main\DB\SqlExpression $executorRevision)
	 * @method bool hasExecutorRevision()
	 * @method bool isExecutorRevisionFilled()
	 * @method bool isExecutorRevisionChanged()
	 * @method \int remindActualExecutorRevision()
	 * @method \int requireExecutorRevision()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection resetExecutorRevision()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection unsetExecutorRevision()
	 * @method \int fillExecutorRevision()
	 * @method \Bitrix\Main\Type\DateTime getCorrectedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection setCorrectedAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $correctedAt)
	 * @method bool hasCorrectedAt()
	 * @method bool isCorrectedAtFilled()
	 * @method bool isCorrectedAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualCorrectedAt()
	 * @method \Bitrix\Main\Type\DateTime requireCorrectedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection resetCorrectedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection unsetCorrectedAt()
	 * @method \Bitrix\Main\Type\DateTime fillCorrectedAt()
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
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection wakeUp($data)
	 */
	class EO_ExecutorCorrection extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorCorrectionTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorCorrectionTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_ExecutorCorrection_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getActorIdList()
	 * @method \int[] fillActorId()
	 * @method \string[] getRequestIdList()
	 * @method \string[] fillRequestId()
	 * @method \string[] getRequestHashList()
	 * @method \string[] fillRequestHash()
	 * @method \int[] getVisitIdList()
	 * @method \int[] fillVisitId()
	 * @method \string[] getPreviousStatusList()
	 * @method \string[] fillPreviousStatus()
	 * @method null|\string[] getPreviousReasonList()
	 * @method null|\string[] fillPreviousReason()
	 * @method null|\string[] getPreviousReasonTextList()
	 * @method null|\string[] fillPreviousReasonText()
	 * @method \int[] getExecutorRevisionList()
	 * @method \int[] fillExecutorRevision()
	 * @method \Bitrix\Main\Type\DateTime[] getCorrectedAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillCorrectedAt()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection_Collection filter(callable $callback)
	 */
	class EO_ExecutorCorrection_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorCorrectionTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorCorrectionTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_ExecutorCorrection_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection_Collection fetchCollection()
	 */
	class EO_ExecutorCorrection_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection_Collection fetchCollection()
	 */
	class EO_ExecutorCorrection_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection_Collection wakeUpCollection($rows)
	 */
	class EO_ExecutorCorrection_Entity extends \Bitrix\Main\ORM\Entity {}
}

/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorEffectTable:stafftrack/lib/Internal/Model/Delivery/ExecutorEffectTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_ExecutorEffect
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorEffectTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \string getEffectType()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect setEffectType(\string|\Bitrix\Main\DB\SqlExpression $effectType)
	 * @method bool hasEffectType()
	 * @method bool isEffectTypeFilled()
	 * @method bool isEffectTypeChanged()
	 * @method \string remindActualEffectType()
	 * @method \string requireEffectType()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect resetEffectType()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect unsetEffectType()
	 * @method \string fillEffectType()
	 * @method \string getOperationId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect setOperationId(\string|\Bitrix\Main\DB\SqlExpression $operationId)
	 * @method bool hasOperationId()
	 * @method bool isOperationIdFilled()
	 * @method bool isOperationIdChanged()
	 * @method \string remindActualOperationId()
	 * @method \string requireOperationId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect resetOperationId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect unsetOperationId()
	 * @method \string fillOperationId()
	 * @method \Bitrix\Main\Type\DateTime getDueAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect setDueAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dueAt)
	 * @method bool hasDueAt()
	 * @method bool isDueAtFilled()
	 * @method bool isDueAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDueAt()
	 * @method \Bitrix\Main\Type\DateTime requireDueAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect resetDueAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect unsetDueAt()
	 * @method \Bitrix\Main\Type\DateTime fillDueAt()
	 * @method \int getAttempts()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect setAttempts(\int|\Bitrix\Main\DB\SqlExpression $attempts)
	 * @method bool hasAttempts()
	 * @method bool isAttemptsFilled()
	 * @method bool isAttemptsChanged()
	 * @method \int remindActualAttempts()
	 * @method \int requireAttempts()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect resetAttempts()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect unsetAttempts()
	 * @method \int fillAttempts()
	 * @method null|\Bitrix\Main\Type\DateTime getLeaseUntil()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect setLeaseUntil(null|\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $leaseUntil)
	 * @method bool hasLeaseUntil()
	 * @method bool isLeaseUntilFilled()
	 * @method bool isLeaseUntilChanged()
	 * @method null|\Bitrix\Main\Type\DateTime remindActualLeaseUntil()
	 * @method null|\Bitrix\Main\Type\DateTime requireLeaseUntil()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect resetLeaseUntil()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect unsetLeaseUntil()
	 * @method null|\Bitrix\Main\Type\DateTime fillLeaseUntil()
	 * @method null|\string getLeaseToken()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect setLeaseToken(null|\string|\Bitrix\Main\DB\SqlExpression $leaseToken)
	 * @method bool hasLeaseToken()
	 * @method bool isLeaseTokenFilled()
	 * @method bool isLeaseTokenChanged()
	 * @method null|\string remindActualLeaseToken()
	 * @method null|\string requireLeaseToken()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect resetLeaseToken()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect unsetLeaseToken()
	 * @method null|\string fillLeaseToken()
	 * @method null|\string getTerminalState()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect setTerminalState(null|\string|\Bitrix\Main\DB\SqlExpression $terminalState)
	 * @method bool hasTerminalState()
	 * @method bool isTerminalStateFilled()
	 * @method bool isTerminalStateChanged()
	 * @method null|\string remindActualTerminalState()
	 * @method null|\string requireTerminalState()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect resetTerminalState()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect unsetTerminalState()
	 * @method null|\string fillTerminalState()
	 * @method null|\string getChatSelection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect setChatSelection(null|\string|\Bitrix\Main\DB\SqlExpression $chatSelection)
	 * @method bool hasChatSelection()
	 * @method bool isChatSelectionFilled()
	 * @method bool isChatSelectionChanged()
	 * @method null|\string remindActualChatSelection()
	 * @method null|\string requireChatSelection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect resetChatSelection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect unsetChatSelection()
	 * @method null|\string fillChatSelection()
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
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect wakeUp($data)
	 */
	class EO_ExecutorEffect extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorEffectTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorEffectTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_ExecutorEffect_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \string[] getEffectTypeList()
	 * @method \string[] fillEffectType()
	 * @method \string[] getOperationIdList()
	 * @method \string[] fillOperationId()
	 * @method \Bitrix\Main\Type\DateTime[] getDueAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDueAt()
	 * @method \int[] getAttemptsList()
	 * @method \int[] fillAttempts()
	 * @method null|\Bitrix\Main\Type\DateTime[] getLeaseUntilList()
	 * @method null|\Bitrix\Main\Type\DateTime[] fillLeaseUntil()
	 * @method null|\string[] getLeaseTokenList()
	 * @method null|\string[] fillLeaseToken()
	 * @method null|\string[] getTerminalStateList()
	 * @method null|\string[] fillTerminalState()
	 * @method null|\string[] getChatSelectionList()
	 * @method null|\string[] fillChatSelection()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect_Collection filter(callable $callback)
	 */
	class EO_ExecutorEffect_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorEffectTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorEffectTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_ExecutorEffect_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect_Collection fetchCollection()
	 */
	class EO_ExecutorEffect_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect_Collection fetchCollection()
	 */
	class EO_ExecutorEffect_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorEffect_Collection wakeUpCollection($rows)
	 */
	class EO_ExecutorEffect_Entity extends \Bitrix\Main\ORM\Entity {}
}

/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorPlanRevisionTable:stafftrack/lib/Internal/Model/Delivery/ExecutorPlanRevisionTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_ExecutorPlanRevision
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorPlanRevisionTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getActorId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision setActorId(\int|\Bitrix\Main\DB\SqlExpression $actorId)
	 * @method bool hasActorId()
	 * @method bool isActorIdFilled()
	 * @method bool isActorIdChanged()
	 * @method \int remindActualActorId()
	 * @method \int requireActorId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision resetActorId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision unsetActorId()
	 * @method \int fillActorId()
	 * @method \Bitrix\Main\Type\Date getPlanDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision setPlanDate(\Bitrix\Main\Type\Date|\Bitrix\Main\DB\SqlExpression $planDate)
	 * @method bool hasPlanDate()
	 * @method bool isPlanDateFilled()
	 * @method bool isPlanDateChanged()
	 * @method \Bitrix\Main\Type\Date remindActualPlanDate()
	 * @method \Bitrix\Main\Type\Date requirePlanDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision resetPlanDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision unsetPlanDate()
	 * @method \Bitrix\Main\Type\Date fillPlanDate()
	 * @method \int getRevision()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision setRevision(\int|\Bitrix\Main\DB\SqlExpression $revision)
	 * @method bool hasRevision()
	 * @method bool isRevisionFilled()
	 * @method bool isRevisionChanged()
	 * @method \int remindActualRevision()
	 * @method \int requireRevision()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision resetRevision()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision unsetRevision()
	 * @method \int fillRevision()
	 * @method null|\string getDigest()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision setDigest(null|\string|\Bitrix\Main\DB\SqlExpression $digest)
	 * @method bool hasDigest()
	 * @method bool isDigestFilled()
	 * @method bool isDigestChanged()
	 * @method null|\string remindActualDigest()
	 * @method null|\string requireDigest()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision resetDigest()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision unsetDigest()
	 * @method null|\string fillDigest()
	 * @method \int getPointCount()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision setPointCount(\int|\Bitrix\Main\DB\SqlExpression $pointCount)
	 * @method bool hasPointCount()
	 * @method bool isPointCountFilled()
	 * @method bool isPointCountChanged()
	 * @method \int remindActualPointCount()
	 * @method \int requirePointCount()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision resetPointCount()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision unsetPointCount()
	 * @method \int fillPointCount()
	 * @method null|\int getEffectId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision setEffectId(null|\int|\Bitrix\Main\DB\SqlExpression $effectId)
	 * @method bool hasEffectId()
	 * @method bool isEffectIdFilled()
	 * @method bool isEffectIdChanged()
	 * @method null|\int remindActualEffectId()
	 * @method null|\int requireEffectId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision resetEffectId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision unsetEffectId()
	 * @method null|\int fillEffectId()
	 * @method \Bitrix\Main\Type\DateTime getScannedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision setScannedAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $scannedAt)
	 * @method bool hasScannedAt()
	 * @method bool isScannedAtFilled()
	 * @method bool isScannedAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualScannedAt()
	 * @method \Bitrix\Main\Type\DateTime requireScannedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision resetScannedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision unsetScannedAt()
	 * @method \Bitrix\Main\Type\DateTime fillScannedAt()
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
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision wakeUp($data)
	 */
	class EO_ExecutorPlanRevision extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorPlanRevisionTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorPlanRevisionTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_ExecutorPlanRevision_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getActorIdList()
	 * @method \int[] fillActorId()
	 * @method \Bitrix\Main\Type\Date[] getPlanDateList()
	 * @method \Bitrix\Main\Type\Date[] fillPlanDate()
	 * @method \int[] getRevisionList()
	 * @method \int[] fillRevision()
	 * @method null|\string[] getDigestList()
	 * @method null|\string[] fillDigest()
	 * @method \int[] getPointCountList()
	 * @method \int[] fillPointCount()
	 * @method null|\int[] getEffectIdList()
	 * @method null|\int[] fillEffectId()
	 * @method \Bitrix\Main\Type\DateTime[] getScannedAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillScannedAt()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision_Collection filter(callable $callback)
	 */
	class EO_ExecutorPlanRevision_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorPlanRevisionTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorPlanRevisionTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_ExecutorPlanRevision_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision_Collection fetchCollection()
	 */
	class EO_ExecutorPlanRevision_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision_Collection fetchCollection()
	 */
	class EO_ExecutorPlanRevision_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlanRevision_Collection wakeUpCollection($rows)
	 */
	class EO_ExecutorPlanRevision_Entity extends \Bitrix\Main\ORM\Entity {}
}

/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorPlanTable:stafftrack/lib/Internal/Model/Delivery/ExecutorPlanTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_ExecutorPlan
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorPlanTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan setVisitId(\int|\Bitrix\Main\DB\SqlExpression $visitId)
	 * @method bool hasVisitId()
	 * @method bool isVisitIdFilled()
	 * @method bool isVisitIdChanged()
	 * @method \int remindActualVisitId()
	 * @method \int requireVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan resetVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan unsetVisitId()
	 * @method \int fillVisitId()
	 * @method \int getStopId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan setStopId(\int|\Bitrix\Main\DB\SqlExpression $stopId)
	 * @method bool hasStopId()
	 * @method bool isStopIdFilled()
	 * @method bool isStopIdChanged()
	 * @method \int remindActualStopId()
	 * @method \int requireStopId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan resetStopId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan unsetStopId()
	 * @method \int fillStopId()
	 * @method \int getRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan setRunId(\int|\Bitrix\Main\DB\SqlExpression $runId)
	 * @method bool hasRunId()
	 * @method bool isRunIdFilled()
	 * @method bool isRunIdChanged()
	 * @method \int remindActualRunId()
	 * @method \int requireRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan resetRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan unsetRunId()
	 * @method \int fillRunId()
	 * @method \int getDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan setDriverId(\int|\Bitrix\Main\DB\SqlExpression $driverId)
	 * @method bool hasDriverId()
	 * @method bool isDriverIdFilled()
	 * @method bool isDriverIdChanged()
	 * @method \int remindActualDriverId()
	 * @method \int requireDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan resetDriverId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan unsetDriverId()
	 * @method \int fillDriverId()
	 * @method \int getIssuerId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan setIssuerId(\int|\Bitrix\Main\DB\SqlExpression $issuerId)
	 * @method bool hasIssuerId()
	 * @method bool isIssuerIdFilled()
	 * @method bool isIssuerIdChanged()
	 * @method \int remindActualIssuerId()
	 * @method \int requireIssuerId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan resetIssuerId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan unsetIssuerId()
	 * @method \int fillIssuerId()
	 * @method \Bitrix\Main\Type\Date getPlanDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan setPlanDate(\Bitrix\Main\Type\Date|\Bitrix\Main\DB\SqlExpression $planDate)
	 * @method bool hasPlanDate()
	 * @method bool isPlanDateFilled()
	 * @method bool isPlanDateChanged()
	 * @method \Bitrix\Main\Type\Date remindActualPlanDate()
	 * @method \Bitrix\Main\Type\Date requirePlanDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan resetPlanDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan unsetPlanDate()
	 * @method \Bitrix\Main\Type\Date fillPlanDate()
	 * @method \Bitrix\Main\Type\DateTime getIssuedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan setIssuedAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $issuedAt)
	 * @method bool hasIssuedAt()
	 * @method bool isIssuedAtFilled()
	 * @method bool isIssuedAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualIssuedAt()
	 * @method \Bitrix\Main\Type\DateTime requireIssuedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan resetIssuedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan unsetIssuedAt()
	 * @method \Bitrix\Main\Type\DateTime fillIssuedAt()
	 * @method \Bitrix\Main\Type\DateTime getFirstIssuedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan setFirstIssuedAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $firstIssuedAt)
	 * @method bool hasFirstIssuedAt()
	 * @method bool isFirstIssuedAtFilled()
	 * @method bool isFirstIssuedAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualFirstIssuedAt()
	 * @method \Bitrix\Main\Type\DateTime requireFirstIssuedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan resetFirstIssuedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan unsetFirstIssuedAt()
	 * @method \Bitrix\Main\Type\DateTime fillFirstIssuedAt()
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
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan wakeUp($data)
	 */
	class EO_ExecutorPlan extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorPlanTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorPlanTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_ExecutorPlan_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getVisitIdList()
	 * @method \int[] fillVisitId()
	 * @method \int[] getStopIdList()
	 * @method \int[] fillStopId()
	 * @method \int[] getRunIdList()
	 * @method \int[] fillRunId()
	 * @method \int[] getDriverIdList()
	 * @method \int[] fillDriverId()
	 * @method \int[] getIssuerIdList()
	 * @method \int[] fillIssuerId()
	 * @method \Bitrix\Main\Type\Date[] getPlanDateList()
	 * @method \Bitrix\Main\Type\Date[] fillPlanDate()
	 * @method \Bitrix\Main\Type\DateTime[] getIssuedAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillIssuedAt()
	 * @method \Bitrix\Main\Type\DateTime[] getFirstIssuedAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillFirstIssuedAt()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan_Collection filter(callable $callback)
	 */
	class EO_ExecutorPlan_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorPlanTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorPlanTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_ExecutorPlan_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan_Collection fetchCollection()
	 */
	class EO_ExecutorPlan_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan_Collection fetchCollection()
	 */
	class EO_ExecutorPlan_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan_Collection wakeUpCollection($rows)
	 */
	class EO_ExecutorPlan_Entity extends \Bitrix\Main\ORM\Entity {}
}

/* ORMENTITYANNOTATION:Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorSubmissionTable:stafftrack/lib/Internal/Model/Delivery/ExecutorSubmissionTable.php */
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_ExecutorSubmission
	 * @see \Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorSubmissionTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getActorId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission setActorId(\int|\Bitrix\Main\DB\SqlExpression $actorId)
	 * @method bool hasActorId()
	 * @method bool isActorIdFilled()
	 * @method bool isActorIdChanged()
	 * @method \int remindActualActorId()
	 * @method \int requireActorId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission resetActorId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission unsetActorId()
	 * @method \int fillActorId()
	 * @method \string getRequestId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission setRequestId(\string|\Bitrix\Main\DB\SqlExpression $requestId)
	 * @method bool hasRequestId()
	 * @method bool isRequestIdFilled()
	 * @method bool isRequestIdChanged()
	 * @method \string remindActualRequestId()
	 * @method \string requireRequestId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission resetRequestId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission unsetRequestId()
	 * @method \string fillRequestId()
	 * @method \string getRequestHash()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission setRequestHash(\string|\Bitrix\Main\DB\SqlExpression $requestHash)
	 * @method bool hasRequestHash()
	 * @method bool isRequestHashFilled()
	 * @method bool isRequestHashChanged()
	 * @method \string remindActualRequestHash()
	 * @method \string requireRequestHash()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission resetRequestHash()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission unsetRequestHash()
	 * @method \string fillRequestHash()
	 * @method \int getVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission setVisitId(\int|\Bitrix\Main\DB\SqlExpression $visitId)
	 * @method bool hasVisitId()
	 * @method bool isVisitIdFilled()
	 * @method bool isVisitIdChanged()
	 * @method \int remindActualVisitId()
	 * @method \int requireVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission resetVisitId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission unsetVisitId()
	 * @method \int fillVisitId()
	 * @method \int getRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission setRunId(\int|\Bitrix\Main\DB\SqlExpression $runId)
	 * @method bool hasRunId()
	 * @method bool isRunIdFilled()
	 * @method bool isRunIdChanged()
	 * @method \int remindActualRunId()
	 * @method \int requireRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission resetRunId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission unsetRunId()
	 * @method \int fillRunId()
	 * @method \int getStopId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission setStopId(\int|\Bitrix\Main\DB\SqlExpression $stopId)
	 * @method bool hasStopId()
	 * @method bool isStopIdFilled()
	 * @method bool isStopIdChanged()
	 * @method \int remindActualStopId()
	 * @method \int requireStopId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission resetStopId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission unsetStopId()
	 * @method \int fillStopId()
	 * @method \Bitrix\Main\Type\Date getPlanDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission setPlanDate(\Bitrix\Main\Type\Date|\Bitrix\Main\DB\SqlExpression $planDate)
	 * @method bool hasPlanDate()
	 * @method bool isPlanDateFilled()
	 * @method bool isPlanDateChanged()
	 * @method \Bitrix\Main\Type\Date remindActualPlanDate()
	 * @method \Bitrix\Main\Type\Date requirePlanDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission resetPlanDate()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission unsetPlanDate()
	 * @method \Bitrix\Main\Type\Date fillPlanDate()
	 * @method \int getCheckInId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission setCheckInId(\int|\Bitrix\Main\DB\SqlExpression $checkInId)
	 * @method bool hasCheckInId()
	 * @method bool isCheckInIdFilled()
	 * @method bool isCheckInIdChanged()
	 * @method \int remindActualCheckInId()
	 * @method \int requireCheckInId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission resetCheckInId()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission unsetCheckInId()
	 * @method \int fillCheckInId()
	 * @method \Bitrix\Main\Type\DateTime getSubmittedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission setSubmittedAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $submittedAt)
	 * @method bool hasSubmittedAt()
	 * @method bool isSubmittedAtFilled()
	 * @method bool isSubmittedAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualSubmittedAt()
	 * @method \Bitrix\Main\Type\DateTime requireSubmittedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission resetSubmittedAt()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission unsetSubmittedAt()
	 * @method \Bitrix\Main\Type\DateTime fillSubmittedAt()
	 * @method \string getInitialStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission setInitialStatus(\string|\Bitrix\Main\DB\SqlExpression $initialStatus)
	 * @method bool hasInitialStatus()
	 * @method bool isInitialStatusFilled()
	 * @method bool isInitialStatusChanged()
	 * @method \string remindActualInitialStatus()
	 * @method \string requireInitialStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission resetInitialStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission unsetInitialStatus()
	 * @method \string fillInitialStatus()
	 * @method \string getExecutorStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission setExecutorStatus(\string|\Bitrix\Main\DB\SqlExpression $executorStatus)
	 * @method bool hasExecutorStatus()
	 * @method bool isExecutorStatusFilled()
	 * @method bool isExecutorStatusChanged()
	 * @method \string remindActualExecutorStatus()
	 * @method \string requireExecutorStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission resetExecutorStatus()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission unsetExecutorStatus()
	 * @method \string fillExecutorStatus()
	 * @method null|\string getExecutorReason()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission setExecutorReason(null|\string|\Bitrix\Main\DB\SqlExpression $executorReason)
	 * @method bool hasExecutorReason()
	 * @method bool isExecutorReasonFilled()
	 * @method bool isExecutorReasonChanged()
	 * @method null|\string remindActualExecutorReason()
	 * @method null|\string requireExecutorReason()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission resetExecutorReason()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission unsetExecutorReason()
	 * @method null|\string fillExecutorReason()
	 * @method null|\string getExecutorReasonText()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission setExecutorReasonText(null|\string|\Bitrix\Main\DB\SqlExpression $executorReasonText)
	 * @method bool hasExecutorReasonText()
	 * @method bool isExecutorReasonTextFilled()
	 * @method bool isExecutorReasonTextChanged()
	 * @method null|\string remindActualExecutorReasonText()
	 * @method null|\string requireExecutorReasonText()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission resetExecutorReasonText()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission unsetExecutorReasonText()
	 * @method null|\string fillExecutorReasonText()
	 * @method \int getExecutorRevision()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission setExecutorRevision(\int|\Bitrix\Main\DB\SqlExpression $executorRevision)
	 * @method bool hasExecutorRevision()
	 * @method bool isExecutorRevisionFilled()
	 * @method bool isExecutorRevisionChanged()
	 * @method \int remindActualExecutorRevision()
	 * @method \int requireExecutorRevision()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission resetExecutorRevision()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission unsetExecutorRevision()
	 * @method \int fillExecutorRevision()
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
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission set($fieldName, $value)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission reset($fieldName)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission wakeUp($data)
	 */
	class EO_ExecutorSubmission extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorSubmissionTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorSubmissionTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * EO_ExecutorSubmission_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getActorIdList()
	 * @method \int[] fillActorId()
	 * @method \string[] getRequestIdList()
	 * @method \string[] fillRequestId()
	 * @method \string[] getRequestHashList()
	 * @method \string[] fillRequestHash()
	 * @method \int[] getVisitIdList()
	 * @method \int[] fillVisitId()
	 * @method \int[] getRunIdList()
	 * @method \int[] fillRunId()
	 * @method \int[] getStopIdList()
	 * @method \int[] fillStopId()
	 * @method \Bitrix\Main\Type\Date[] getPlanDateList()
	 * @method \Bitrix\Main\Type\Date[] fillPlanDate()
	 * @method \int[] getCheckInIdList()
	 * @method \int[] fillCheckInId()
	 * @method \Bitrix\Main\Type\DateTime[] getSubmittedAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillSubmittedAt()
	 * @method \string[] getInitialStatusList()
	 * @method \string[] fillInitialStatus()
	 * @method \string[] getExecutorStatusList()
	 * @method \string[] fillExecutorStatus()
	 * @method null|\string[] getExecutorReasonList()
	 * @method null|\string[] fillExecutorReason()
	 * @method null|\string[] getExecutorReasonTextList()
	 * @method null|\string[] fillExecutorReasonText()
	 * @method \int[] getExecutorRevisionList()
	 * @method \int[] fillExecutorRevision()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission $object)
	 * @method bool has(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission getByPrimary($primary)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission[] getAll()
	 * @method bool remove(\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission_Collection merge(?\Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission|null find(callable $callback)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission_Collection filter(callable $callback)
	 */
	class EO_ExecutorSubmission_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorSubmissionTable */
		static public $dataClass = '\Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorSubmissionTable';
	}
}
namespace Bitrix\StaffTrack\Internal\Model\Delivery {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_ExecutorSubmission_Result exec()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission_Collection fetchCollection()
	 */
	class EO_ExecutorSubmission_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission fetchObject()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission_Collection fetchCollection()
	 */
	class EO_ExecutorSubmission_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission createObject($setDefaultValues = true)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission_Collection createCollection()
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission wakeUpObject($row)
	 * @method \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission_Collection wakeUpCollection($rows)
	 */
	class EO_ExecutorSubmission_Entity extends \Bitrix\Main\ORM\Entity {}
}
