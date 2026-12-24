<?php

/* ORMENTITYANNOTATION:Bitrix\AiAssistant\Trigger\Model\AccessTriggerTable:aiassistant/lib/trigger/model/accesstriggertable.php */
namespace Bitrix\AiAssistant\Trigger\Model {
	/**
	 * EO_AccessTrigger
	 * @see \Bitrix\AiAssistant\Trigger\Model\AccessTriggerTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getTriggerId()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger setTriggerId(\int|\Bitrix\Main\DB\SqlExpression $triggerId)
	 * @method bool hasTriggerId()
	 * @method bool isTriggerIdFilled()
	 * @method bool isTriggerIdChanged()
	 * @method \string getAccessCode()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger setAccessCode(\string|\Bitrix\Main\DB\SqlExpression $accessCode)
	 * @method bool hasAccessCode()
	 * @method bool isAccessCodeFilled()
	 * @method bool isAccessCodeChanged()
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
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger set($fieldName, $value)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger reset($fieldName)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger wakeUp($data)
	 */
	class EO_AccessTrigger extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\AiAssistant\Trigger\Model\AccessTriggerTable */
		static public $dataClass = '\Bitrix\AiAssistant\Trigger\Model\AccessTriggerTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\AiAssistant\Trigger\Model {
	/**
	 * EO_AccessTrigger_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getTriggerIdList()
	 * @method \string[] getAccessCodeList()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger $object)
	 * @method bool has(\Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger getByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger[] getAll()
	 * @method bool remove(\Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger_Collection merge(?\Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger|null find(callable $callback)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger_Collection filter(callable $callback)
	 */
	class EO_AccessTrigger_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\AiAssistant\Trigger\Model\AccessTriggerTable */
		static public $dataClass = '\Bitrix\AiAssistant\Trigger\Model\AccessTriggerTable';
	}
}
namespace Bitrix\AiAssistant\Trigger\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_AccessTrigger_Result exec()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger fetchObject()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger_Collection fetchCollection()
	 */
	class EO_AccessTrigger_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger fetchObject()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger_Collection fetchCollection()
	 */
	class EO_AccessTrigger_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger createObject($setDefaultValues = true)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger_Collection createCollection()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger wakeUpObject($row)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_AccessTrigger_Collection wakeUpCollection($rows)
	 */
	class EO_AccessTrigger_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\AiAssistant\Trigger\Model\ModuleTriggerTable:aiassistant/lib/trigger/model/moduletriggertable.php */
namespace Bitrix\AiAssistant\Trigger\Model {
	/**
	 * EO_ModuleTrigger
	 * @see \Bitrix\AiAssistant\Trigger\Model\ModuleTriggerTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getTriggerId()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger setTriggerId(\int|\Bitrix\Main\DB\SqlExpression $triggerId)
	 * @method bool hasTriggerId()
	 * @method bool isTriggerIdFilled()
	 * @method bool isTriggerIdChanged()
	 * @method \string getModule()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger setModule(\string|\Bitrix\Main\DB\SqlExpression $module)
	 * @method bool hasModule()
	 * @method bool isModuleFilled()
	 * @method bool isModuleChanged()
	 * @method \string getUrl()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger setUrl(\string|\Bitrix\Main\DB\SqlExpression $url)
	 * @method bool hasUrl()
	 * @method bool isUrlFilled()
	 * @method bool isUrlChanged()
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
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger set($fieldName, $value)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger reset($fieldName)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger wakeUp($data)
	 */
	class EO_ModuleTrigger extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\AiAssistant\Trigger\Model\ModuleTriggerTable */
		static public $dataClass = '\Bitrix\AiAssistant\Trigger\Model\ModuleTriggerTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\AiAssistant\Trigger\Model {
	/**
	 * EO_ModuleTrigger_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getTriggerIdList()
	 * @method \string[] getModuleList()
	 * @method \string[] getUrlList()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger $object)
	 * @method bool has(\Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger getByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger[] getAll()
	 * @method bool remove(\Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger_Collection merge(?\Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger|null find(callable $callback)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger_Collection filter(callable $callback)
	 */
	class EO_ModuleTrigger_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\AiAssistant\Trigger\Model\ModuleTriggerTable */
		static public $dataClass = '\Bitrix\AiAssistant\Trigger\Model\ModuleTriggerTable';
	}
}
namespace Bitrix\AiAssistant\Trigger\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_ModuleTrigger_Result exec()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger fetchObject()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger_Collection fetchCollection()
	 */
	class EO_ModuleTrigger_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger fetchObject()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger_Collection fetchCollection()
	 */
	class EO_ModuleTrigger_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger createObject($setDefaultValues = true)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger_Collection createCollection()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger wakeUpObject($row)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger_Collection wakeUpCollection($rows)
	 */
	class EO_ModuleTrigger_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\AiAssistant\Trigger\Model\TriggerTable:aiassistant/lib/trigger/model/triggertable.php */
namespace Bitrix\AiAssistant\Trigger\Model {
	/**
	 * EO_Trigger
	 * @see \Bitrix\AiAssistant\Trigger\Model\TriggerTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \string getClassForWork()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger setClassForWork(\string|\Bitrix\Main\DB\SqlExpression $classForWork)
	 * @method bool hasClassForWork()
	 * @method bool isClassForWorkFilled()
	 * @method bool isClassForWorkChanged()
	 * @method \string remindActualClassForWork()
	 * @method \string requireClassForWork()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger resetClassForWork()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger unsetClassForWork()
	 * @method \string fillClassForWork()
	 * @method \string getModuleName()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger setModuleName(\string|\Bitrix\Main\DB\SqlExpression $moduleName)
	 * @method bool hasModuleName()
	 * @method bool isModuleNameFilled()
	 * @method bool isModuleNameChanged()
	 * @method \string remindActualModuleName()
	 * @method \string requireModuleName()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger resetModuleName()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger unsetModuleName()
	 * @method \string fillModuleName()
	 * @method \string getRestartRule()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger setRestartRule(\string|\Bitrix\Main\DB\SqlExpression $restartRule)
	 * @method bool hasRestartRule()
	 * @method bool isRestartRuleFilled()
	 * @method bool isRestartRuleChanged()
	 * @method \string remindActualRestartRule()
	 * @method \string requireRestartRule()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger resetRestartRule()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger unsetRestartRule()
	 * @method \string fillRestartRule()
	 * @method \int getRestartTimeValue()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger setRestartTimeValue(\int|\Bitrix\Main\DB\SqlExpression $restartTimeValue)
	 * @method bool hasRestartTimeValue()
	 * @method bool isRestartTimeValueFilled()
	 * @method bool isRestartTimeValueChanged()
	 * @method \int remindActualRestartTimeValue()
	 * @method \int requireRestartTimeValue()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger resetRestartTimeValue()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger unsetRestartTimeValue()
	 * @method \int fillRestartTimeValue()
	 * @method \boolean getEnableUserLock()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger setEnableUserLock(\boolean|\Bitrix\Main\DB\SqlExpression $enableUserLock)
	 * @method bool hasEnableUserLock()
	 * @method bool isEnableUserLockFilled()
	 * @method bool isEnableUserLockChanged()
	 * @method \boolean remindActualEnableUserLock()
	 * @method \boolean requireEnableUserLock()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger resetEnableUserLock()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger unsetEnableUserLock()
	 * @method \boolean fillEnableUserLock()
	 * @method \int getUserLockTime()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger setUserLockTime(\int|\Bitrix\Main\DB\SqlExpression $userLockTime)
	 * @method bool hasUserLockTime()
	 * @method bool isUserLockTimeFilled()
	 * @method bool isUserLockTimeChanged()
	 * @method \int remindActualUserLockTime()
	 * @method \int requireUserLockTime()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger resetUserLockTime()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger unsetUserLockTime()
	 * @method \int fillUserLockTime()
	 * @method \boolean getEnableConcurrencyLock()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger setEnableConcurrencyLock(\boolean|\Bitrix\Main\DB\SqlExpression $enableConcurrencyLock)
	 * @method bool hasEnableConcurrencyLock()
	 * @method bool isEnableConcurrencyLockFilled()
	 * @method bool isEnableConcurrencyLockChanged()
	 * @method \boolean remindActualEnableConcurrencyLock()
	 * @method \boolean requireEnableConcurrencyLock()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger resetEnableConcurrencyLock()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger unsetEnableConcurrencyLock()
	 * @method \boolean fillEnableConcurrencyLock()
	 * @method \int getConcurrencyLockTime()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger setConcurrencyLockTime(\int|\Bitrix\Main\DB\SqlExpression $concurrencyLockTime)
	 * @method bool hasConcurrencyLockTime()
	 * @method bool isConcurrencyLockTimeFilled()
	 * @method bool isConcurrencyLockTimeChanged()
	 * @method \int remindActualConcurrencyLockTime()
	 * @method \int requireConcurrencyLockTime()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger resetConcurrencyLockTime()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger unsetConcurrencyLockTime()
	 * @method \int fillConcurrencyLockTime()
	 * @method \boolean getIsActive()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger setIsActive(\boolean|\Bitrix\Main\DB\SqlExpression $isActive)
	 * @method bool hasIsActive()
	 * @method bool isIsActiveFilled()
	 * @method bool isIsActiveChanged()
	 * @method \boolean remindActualIsActive()
	 * @method \boolean requireIsActive()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger resetIsActive()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger unsetIsActive()
	 * @method \boolean fillIsActive()
	 * @method \int getPriority()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger setPriority(\int|\Bitrix\Main\DB\SqlExpression $priority)
	 * @method bool hasPriority()
	 * @method bool isPriorityFilled()
	 * @method bool isPriorityChanged()
	 * @method \int remindActualPriority()
	 * @method \int requirePriority()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger resetPriority()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger unsetPriority()
	 * @method \int fillPriority()
	 * @method \string getUrlMatchType()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger setUrlMatchType(\string|\Bitrix\Main\DB\SqlExpression $urlMatchType)
	 * @method bool hasUrlMatchType()
	 * @method bool isUrlMatchTypeFilled()
	 * @method bool isUrlMatchTypeChanged()
	 * @method \string remindActualUrlMatchType()
	 * @method \string requireUrlMatchType()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger resetUrlMatchType()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger unsetUrlMatchType()
	 * @method \string fillUrlMatchType()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger getTriggerProgress()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger remindActualTriggerProgress()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger requireTriggerProgress()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger setTriggerProgress(\Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger $object)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger resetTriggerProgress()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger unsetTriggerProgress()
	 * @method bool hasTriggerProgress()
	 * @method bool isTriggerProgressFilled()
	 * @method bool isTriggerProgressChanged()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger fillTriggerProgress()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger getTriggerRestart()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger remindActualTriggerRestart()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger requireTriggerRestart()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger setTriggerRestart(\Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger $object)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger resetTriggerRestart()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger unsetTriggerRestart()
	 * @method bool hasTriggerRestart()
	 * @method bool isTriggerRestartFilled()
	 * @method bool isTriggerRestartChanged()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger fillTriggerRestart()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger getTriggerModule()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger remindActualTriggerModule()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger requireTriggerModule()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger setTriggerModule(\Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger $object)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger resetTriggerModule()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger unsetTriggerModule()
	 * @method bool hasTriggerModule()
	 * @method bool isTriggerModuleFilled()
	 * @method bool isTriggerModuleChanged()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger fillTriggerModule()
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
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger set($fieldName, $value)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger reset($fieldName)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_Trigger wakeUp($data)
	 */
	class EO_Trigger extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\AiAssistant\Trigger\Model\TriggerTable */
		static public $dataClass = '\Bitrix\AiAssistant\Trigger\Model\TriggerTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\AiAssistant\Trigger\Model {
	/**
	 * EO_Trigger_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \string[] getClassForWorkList()
	 * @method \string[] fillClassForWork()
	 * @method \string[] getModuleNameList()
	 * @method \string[] fillModuleName()
	 * @method \string[] getRestartRuleList()
	 * @method \string[] fillRestartRule()
	 * @method \int[] getRestartTimeValueList()
	 * @method \int[] fillRestartTimeValue()
	 * @method \boolean[] getEnableUserLockList()
	 * @method \boolean[] fillEnableUserLock()
	 * @method \int[] getUserLockTimeList()
	 * @method \int[] fillUserLockTime()
	 * @method \boolean[] getEnableConcurrencyLockList()
	 * @method \boolean[] fillEnableConcurrencyLock()
	 * @method \int[] getConcurrencyLockTimeList()
	 * @method \int[] fillConcurrencyLockTime()
	 * @method \boolean[] getIsActiveList()
	 * @method \boolean[] fillIsActive()
	 * @method \int[] getPriorityList()
	 * @method \int[] fillPriority()
	 * @method \string[] getUrlMatchTypeList()
	 * @method \string[] fillUrlMatchType()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger[] getTriggerProgressList()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger_Collection getTriggerProgressCollection()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger_Collection fillTriggerProgress()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger[] getTriggerRestartList()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger_Collection getTriggerRestartCollection()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger_Collection fillTriggerRestart()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger[] getTriggerModuleList()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger_Collection getTriggerModuleCollection()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ModuleTrigger_Collection fillTriggerModule()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\AiAssistant\Trigger\Model\EO_Trigger $object)
	 * @method bool has(\Bitrix\AiAssistant\Trigger\Model\EO_Trigger $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger getByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger[] getAll()
	 * @method bool remove(\Bitrix\AiAssistant\Trigger\Model\EO_Trigger $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_Trigger_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger_Collection merge(?\Bitrix\AiAssistant\Trigger\Model\EO_Trigger_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger|null find(callable $callback)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger_Collection filter(callable $callback)
	 */
	class EO_Trigger_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\AiAssistant\Trigger\Model\TriggerTable */
		static public $dataClass = '\Bitrix\AiAssistant\Trigger\Model\TriggerTable';
	}
}
namespace Bitrix\AiAssistant\Trigger\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_Trigger_Result exec()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger fetchObject()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger_Collection fetchCollection()
	 */
	class EO_Trigger_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger fetchObject()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger_Collection fetchCollection()
	 */
	class EO_Trigger_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger createObject($setDefaultValues = true)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger_Collection createCollection()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger wakeUpObject($row)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_Trigger_Collection wakeUpCollection($rows)
	 */
	class EO_Trigger_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\AiAssistant\Trigger\Model\RestartTriggerTable:aiassistant/lib/trigger/model/restarttriggertable.php */
namespace Bitrix\AiAssistant\Trigger\Model {
	/**
	 * EO_RestartTrigger
	 * @see \Bitrix\AiAssistant\Trigger\Model\RestartTriggerTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getTriggerId()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger setTriggerId(\int|\Bitrix\Main\DB\SqlExpression $triggerId)
	 * @method bool hasTriggerId()
	 * @method bool isTriggerIdFilled()
	 * @method bool isTriggerIdChanged()
	 * @method \int getUserId()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger setUserId(\int|\Bitrix\Main\DB\SqlExpression $userId)
	 * @method bool hasUserId()
	 * @method bool isUserIdFilled()
	 * @method bool isUserIdChanged()
	 * @method \Bitrix\Main\Type\DateTime getFirstStart()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger setFirstStart(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $firstStart)
	 * @method bool hasFirstStart()
	 * @method bool isFirstStartFilled()
	 * @method bool isFirstStartChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualFirstStart()
	 * @method \Bitrix\Main\Type\DateTime requireFirstStart()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger resetFirstStart()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger unsetFirstStart()
	 * @method \Bitrix\Main\Type\DateTime fillFirstStart()
	 * @method \Bitrix\Main\Type\DateTime getLastUpdate()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger setLastUpdate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $lastUpdate)
	 * @method bool hasLastUpdate()
	 * @method bool isLastUpdateFilled()
	 * @method bool isLastUpdateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualLastUpdate()
	 * @method \Bitrix\Main\Type\DateTime requireLastUpdate()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger resetLastUpdate()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger unsetLastUpdate()
	 * @method \Bitrix\Main\Type\DateTime fillLastUpdate()
	 * @method \Bitrix\Main\Type\DateTime getNextStart()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger setNextStart(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $nextStart)
	 * @method bool hasNextStart()
	 * @method bool isNextStartFilled()
	 * @method bool isNextStartChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualNextStart()
	 * @method \Bitrix\Main\Type\DateTime requireNextStart()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger resetNextStart()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger unsetNextStart()
	 * @method \Bitrix\Main\Type\DateTime fillNextStart()
	 * @method \int getStatus()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger setStatus(\int|\Bitrix\Main\DB\SqlExpression $status)
	 * @method bool hasStatus()
	 * @method bool isStatusFilled()
	 * @method bool isStatusChanged()
	 * @method \int remindActualStatus()
	 * @method \int requireStatus()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger resetStatus()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger unsetStatus()
	 * @method \int fillStatus()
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
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger set($fieldName, $value)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger reset($fieldName)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger wakeUp($data)
	 */
	class EO_RestartTrigger extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\AiAssistant\Trigger\Model\RestartTriggerTable */
		static public $dataClass = '\Bitrix\AiAssistant\Trigger\Model\RestartTriggerTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\AiAssistant\Trigger\Model {
	/**
	 * EO_RestartTrigger_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getTriggerIdList()
	 * @method \int[] getUserIdList()
	 * @method \Bitrix\Main\Type\DateTime[] getFirstStartList()
	 * @method \Bitrix\Main\Type\DateTime[] fillFirstStart()
	 * @method \Bitrix\Main\Type\DateTime[] getLastUpdateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillLastUpdate()
	 * @method \Bitrix\Main\Type\DateTime[] getNextStartList()
	 * @method \Bitrix\Main\Type\DateTime[] fillNextStart()
	 * @method \int[] getStatusList()
	 * @method \int[] fillStatus()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger $object)
	 * @method bool has(\Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger getByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger[] getAll()
	 * @method bool remove(\Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger_Collection merge(?\Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger|null find(callable $callback)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger_Collection filter(callable $callback)
	 */
	class EO_RestartTrigger_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\AiAssistant\Trigger\Model\RestartTriggerTable */
		static public $dataClass = '\Bitrix\AiAssistant\Trigger\Model\RestartTriggerTable';
	}
}
namespace Bitrix\AiAssistant\Trigger\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_RestartTrigger_Result exec()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger fetchObject()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger_Collection fetchCollection()
	 */
	class EO_RestartTrigger_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger fetchObject()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger_Collection fetchCollection()
	 */
	class EO_RestartTrigger_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger createObject($setDefaultValues = true)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger_Collection createCollection()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger wakeUpObject($row)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_RestartTrigger_Collection wakeUpCollection($rows)
	 */
	class EO_RestartTrigger_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\AiAssistant\Trigger\Model\ProgressTriggerTable:aiassistant/lib/trigger/model/progresstriggertable.php */
namespace Bitrix\AiAssistant\Trigger\Model {
	/**
	 * EO_ProgressTrigger
	 * @see \Bitrix\AiAssistant\Trigger\Model\ProgressTriggerTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getUserId()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger setUserId(\int|\Bitrix\Main\DB\SqlExpression $userId)
	 * @method bool hasUserId()
	 * @method bool isUserIdFilled()
	 * @method bool isUserIdChanged()
	 * @method \int remindActualUserId()
	 * @method \int requireUserId()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger resetUserId()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger unsetUserId()
	 * @method \int fillUserId()
	 * @method \int getTriggerId()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger setTriggerId(\int|\Bitrix\Main\DB\SqlExpression $triggerId)
	 * @method bool hasTriggerId()
	 * @method bool isTriggerIdFilled()
	 * @method bool isTriggerIdChanged()
	 * @method \int remindActualTriggerId()
	 * @method \int requireTriggerId()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger resetTriggerId()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger unsetTriggerId()
	 * @method \int fillTriggerId()
	 * @method \Bitrix\Main\Type\DateTime getDateStart()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger setDateStart(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateStart)
	 * @method bool hasDateStart()
	 * @method bool isDateStartFilled()
	 * @method bool isDateStartChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateStart()
	 * @method \Bitrix\Main\Type\DateTime requireDateStart()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger resetDateStart()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger unsetDateStart()
	 * @method \Bitrix\Main\Type\DateTime fillDateStart()
	 * @method \Bitrix\Main\Type\DateTime getDateEdit()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger setDateEdit(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateEdit)
	 * @method bool hasDateEdit()
	 * @method bool isDateEditFilled()
	 * @method bool isDateEditChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateEdit()
	 * @method \Bitrix\Main\Type\DateTime requireDateEdit()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger resetDateEdit()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger unsetDateEdit()
	 * @method \Bitrix\Main\Type\DateTime fillDateEdit()
	 * @method \int getStatus()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger setStatus(\int|\Bitrix\Main\DB\SqlExpression $status)
	 * @method bool hasStatus()
	 * @method bool isStatusFilled()
	 * @method bool isStatusChanged()
	 * @method \int remindActualStatus()
	 * @method \int requireStatus()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger resetStatus()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger unsetStatus()
	 * @method \int fillStatus()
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
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger set($fieldName, $value)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger reset($fieldName)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger wakeUp($data)
	 */
	class EO_ProgressTrigger extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\AiAssistant\Trigger\Model\ProgressTriggerTable */
		static public $dataClass = '\Bitrix\AiAssistant\Trigger\Model\ProgressTriggerTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\AiAssistant\Trigger\Model {
	/**
	 * EO_ProgressTrigger_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getUserIdList()
	 * @method \int[] fillUserId()
	 * @method \int[] getTriggerIdList()
	 * @method \int[] fillTriggerId()
	 * @method \Bitrix\Main\Type\DateTime[] getDateStartList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateStart()
	 * @method \Bitrix\Main\Type\DateTime[] getDateEditList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateEdit()
	 * @method \int[] getStatusList()
	 * @method \int[] fillStatus()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger $object)
	 * @method bool has(\Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger getByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger[] getAll()
	 * @method bool remove(\Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger_Collection merge(?\Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger|null find(callable $callback)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger_Collection filter(callable $callback)
	 */
	class EO_ProgressTrigger_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\AiAssistant\Trigger\Model\ProgressTriggerTable */
		static public $dataClass = '\Bitrix\AiAssistant\Trigger\Model\ProgressTriggerTable';
	}
}
namespace Bitrix\AiAssistant\Trigger\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_ProgressTrigger_Result exec()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger fetchObject()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger_Collection fetchCollection()
	 */
	class EO_ProgressTrigger_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger fetchObject()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger_Collection fetchCollection()
	 */
	class EO_ProgressTrigger_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger createObject($setDefaultValues = true)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger_Collection createCollection()
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger wakeUpObject($row)
	 * @method \Bitrix\AiAssistant\Trigger\Model\EO_ProgressTrigger_Collection wakeUpCollection($rows)
	 */
	class EO_ProgressTrigger_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\AiAssistant\Model\AiAssistantProfileTable:aiassistant/lib/model/aiassistantprofiletable.php */
namespace Bitrix\AiAssistant\Model {
	/**
	 * AiAssistantProfile
	 * @see \Bitrix\AiAssistant\Model\AiAssistantProfileTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \string getModuleId()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile setModuleId(\string|\Bitrix\Main\DB\SqlExpression $moduleId)
	 * @method bool hasModuleId()
	 * @method bool isModuleIdFilled()
	 * @method bool isModuleIdChanged()
	 * @method \string remindActualModuleId()
	 * @method \string requireModuleId()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile resetModuleId()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile unsetModuleId()
	 * @method \string fillModuleId()
	 * @method \string getEntityType()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile setEntityType(\string|\Bitrix\Main\DB\SqlExpression $entityType)
	 * @method bool hasEntityType()
	 * @method bool isEntityTypeFilled()
	 * @method bool isEntityTypeChanged()
	 * @method \string remindActualEntityType()
	 * @method \string requireEntityType()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile resetEntityType()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile unsetEntityType()
	 * @method \string fillEntityType()
	 * @method \string getEntityId()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile setEntityId(\string|\Bitrix\Main\DB\SqlExpression $entityId)
	 * @method bool hasEntityId()
	 * @method bool isEntityIdFilled()
	 * @method bool isEntityIdChanged()
	 * @method \string remindActualEntityId()
	 * @method \string requireEntityId()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile resetEntityId()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile unsetEntityId()
	 * @method \string fillEntityId()
	 * @method \string getBlockType()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile setBlockType(\string|\Bitrix\Main\DB\SqlExpression $blockType)
	 * @method bool hasBlockType()
	 * @method bool isBlockTypeFilled()
	 * @method bool isBlockTypeChanged()
	 * @method \string remindActualBlockType()
	 * @method \string requireBlockType()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile resetBlockType()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile unsetBlockType()
	 * @method \string fillBlockType()
	 * @method \string getDataKey()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile setDataKey(\string|\Bitrix\Main\DB\SqlExpression $dataKey)
	 * @method bool hasDataKey()
	 * @method bool isDataKeyFilled()
	 * @method bool isDataKeyChanged()
	 * @method \string remindActualDataKey()
	 * @method \string requireDataKey()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile resetDataKey()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile unsetDataKey()
	 * @method \string fillDataKey()
	 * @method array getDataValue()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile setDataValue(array|\Bitrix\Main\DB\SqlExpression $dataValue)
	 * @method bool hasDataValue()
	 * @method bool isDataValueFilled()
	 * @method bool isDataValueChanged()
	 * @method array remindActualDataValue()
	 * @method array requireDataValue()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile resetDataValue()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile unsetDataValue()
	 * @method array fillDataValue()
	 * @method \Bitrix\Main\Type\DateTime getUpdatedAt()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile setUpdatedAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $updatedAt)
	 * @method bool hasUpdatedAt()
	 * @method bool isUpdatedAtFilled()
	 * @method bool isUpdatedAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualUpdatedAt()
	 * @method \Bitrix\Main\Type\DateTime requireUpdatedAt()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile resetUpdatedAt()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile unsetUpdatedAt()
	 * @method \Bitrix\Main\Type\DateTime fillUpdatedAt()
	 * @method \Bitrix\Main\Type\DateTime getExpiresAt()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile setExpiresAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $expiresAt)
	 * @method bool hasExpiresAt()
	 * @method bool isExpiresAtFilled()
	 * @method bool isExpiresAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualExpiresAt()
	 * @method \Bitrix\Main\Type\DateTime requireExpiresAt()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile resetExpiresAt()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile unsetExpiresAt()
	 * @method \Bitrix\Main\Type\DateTime fillExpiresAt()
	 * @method \string getRightsMode()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile setRightsMode(\string|\Bitrix\Main\DB\SqlExpression $rightsMode)
	 * @method bool hasRightsMode()
	 * @method bool isRightsModeFilled()
	 * @method bool isRightsModeChanged()
	 * @method \string remindActualRightsMode()
	 * @method \string requireRightsMode()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile resetRightsMode()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile unsetRightsMode()
	 * @method \string fillRightsMode()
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
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile set($fieldName, $value)
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile reset($fieldName)
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\AiAssistant\Context\Model\AiAssistantProfile wakeUp($data)
	 */
	class EO_AiAssistantProfile extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\AiAssistant\Model\AiAssistantProfileTable */
		static public $dataClass = '\Bitrix\AiAssistant\Model\AiAssistantProfileTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\AiAssistant\Model {
	/**
	 * EO_AiAssistantProfile_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \string[] getModuleIdList()
	 * @method \string[] fillModuleId()
	 * @method \string[] getEntityTypeList()
	 * @method \string[] fillEntityType()
	 * @method \string[] getEntityIdList()
	 * @method \string[] fillEntityId()
	 * @method \string[] getBlockTypeList()
	 * @method \string[] fillBlockType()
	 * @method \string[] getDataKeyList()
	 * @method \string[] fillDataKey()
	 * @method array[] getDataValueList()
	 * @method array[] fillDataValue()
	 * @method \Bitrix\Main\Type\DateTime[] getUpdatedAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillUpdatedAt()
	 * @method \Bitrix\Main\Type\DateTime[] getExpiresAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillExpiresAt()
	 * @method \string[] getRightsModeList()
	 * @method \string[] fillRightsMode()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\AiAssistant\Context\Model\AiAssistantProfile $object)
	 * @method bool has(\Bitrix\AiAssistant\Context\Model\AiAssistantProfile $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile getByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile[] getAll()
	 * @method bool remove(\Bitrix\AiAssistant\Context\Model\AiAssistantProfile $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\AiAssistant\Model\EO_AiAssistantProfile_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\AiAssistant\Model\EO_AiAssistantProfile_Collection merge(?\Bitrix\AiAssistant\Model\EO_AiAssistantProfile_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile|null find(callable $callback)
	 * @method \Bitrix\AiAssistant\Model\EO_AiAssistantProfile_Collection filter(callable $callback)
	 */
	class EO_AiAssistantProfile_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\AiAssistant\Model\AiAssistantProfileTable */
		static public $dataClass = '\Bitrix\AiAssistant\Model\AiAssistantProfileTable';
	}
}
namespace Bitrix\AiAssistant\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_AiAssistantProfile_Result exec()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile fetchObject()
	 * @method \Bitrix\AiAssistant\Model\EO_AiAssistantProfile_Collection fetchCollection()
	 */
	class EO_AiAssistantProfile_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile fetchObject()
	 * @method \Bitrix\AiAssistant\Model\EO_AiAssistantProfile_Collection fetchCollection()
	 */
	class EO_AiAssistantProfile_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile createObject($setDefaultValues = true)
	 * @method \Bitrix\AiAssistant\Model\EO_AiAssistantProfile_Collection createCollection()
	 * @method \Bitrix\AiAssistant\Context\Model\AiAssistantProfile wakeUpObject($row)
	 * @method \Bitrix\AiAssistant\Model\EO_AiAssistantProfile_Collection wakeUpCollection($rows)
	 */
	class EO_AiAssistantProfile_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\AiAssistant\Core\Model\MartaSessionTable:aiassistant/lib/core/model/martasessiontable.php */
namespace Bitrix\AiAssistant\Core\Model {
	/**
	 * EO_MartaSession
	 * @see \Bitrix\AiAssistant\Core\Model\MartaSessionTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \string getContextId()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession setContextId(\string|\Bitrix\Main\DB\SqlExpression $contextId)
	 * @method bool hasContextId()
	 * @method bool isContextIdFilled()
	 * @method bool isContextIdChanged()
	 * @method \int getChatId()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession setChatId(\int|\Bitrix\Main\DB\SqlExpression $chatId)
	 * @method bool hasChatId()
	 * @method bool isChatIdFilled()
	 * @method bool isChatIdChanged()
	 * @method \int remindActualChatId()
	 * @method \int requireChatId()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession resetChatId()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession unsetChatId()
	 * @method \int fillChatId()
	 * @method \int getUserId()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession setUserId(\int|\Bitrix\Main\DB\SqlExpression $userId)
	 * @method bool hasUserId()
	 * @method bool isUserIdFilled()
	 * @method bool isUserIdChanged()
	 * @method \int remindActualUserId()
	 * @method \int requireUserId()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession resetUserId()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession unsetUserId()
	 * @method \int fillUserId()
	 * @method \int getMessageId()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession setMessageId(\int|\Bitrix\Main\DB\SqlExpression $messageId)
	 * @method bool hasMessageId()
	 * @method bool isMessageIdFilled()
	 * @method bool isMessageIdChanged()
	 * @method \int remindActualMessageId()
	 * @method \int requireMessageId()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession resetMessageId()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession unsetMessageId()
	 * @method \int fillMessageId()
	 * @method null|\int getBotId()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession setBotId(null|\int|\Bitrix\Main\DB\SqlExpression $botId)
	 * @method bool hasBotId()
	 * @method bool isBotIdFilled()
	 * @method bool isBotIdChanged()
	 * @method null|\int remindActualBotId()
	 * @method null|\int requireBotId()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession resetBotId()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession unsetBotId()
	 * @method null|\int fillBotId()
	 * @method \Bitrix\Main\Type\DateTime getCreatedAt()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession setCreatedAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $createdAt)
	 * @method bool hasCreatedAt()
	 * @method bool isCreatedAtFilled()
	 * @method bool isCreatedAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualCreatedAt()
	 * @method \Bitrix\Main\Type\DateTime requireCreatedAt()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession resetCreatedAt()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession unsetCreatedAt()
	 * @method \Bitrix\Main\Type\DateTime fillCreatedAt()
	 * @method \Bitrix\Main\Type\DateTime getExpiresAt()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession setExpiresAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $expiresAt)
	 * @method bool hasExpiresAt()
	 * @method bool isExpiresAtFilled()
	 * @method bool isExpiresAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualExpiresAt()
	 * @method \Bitrix\Main\Type\DateTime requireExpiresAt()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession resetExpiresAt()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession unsetExpiresAt()
	 * @method \Bitrix\Main\Type\DateTime fillExpiresAt()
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
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession set($fieldName, $value)
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession reset($fieldName)
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\AiAssistant\Core\Model\EO_MartaSession wakeUp($data)
	 */
	class EO_MartaSession extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\AiAssistant\Core\Model\MartaSessionTable */
		static public $dataClass = '\Bitrix\AiAssistant\Core\Model\MartaSessionTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\AiAssistant\Core\Model {
	/**
	 * EO_MartaSession_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \string[] getContextIdList()
	 * @method \int[] getChatIdList()
	 * @method \int[] fillChatId()
	 * @method \int[] getUserIdList()
	 * @method \int[] fillUserId()
	 * @method \int[] getMessageIdList()
	 * @method \int[] fillMessageId()
	 * @method null|\int[] getBotIdList()
	 * @method null|\int[] fillBotId()
	 * @method \Bitrix\Main\Type\DateTime[] getCreatedAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillCreatedAt()
	 * @method \Bitrix\Main\Type\DateTime[] getExpiresAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillExpiresAt()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\AiAssistant\Core\Model\EO_MartaSession $object)
	 * @method bool has(\Bitrix\AiAssistant\Core\Model\EO_MartaSession $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession getByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession[] getAll()
	 * @method bool remove(\Bitrix\AiAssistant\Core\Model\EO_MartaSession $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\AiAssistant\Core\Model\EO_MartaSession_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession_Collection merge(?\Bitrix\AiAssistant\Core\Model\EO_MartaSession_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession|null find(callable $callback)
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession_Collection filter(callable $callback)
	 */
	class EO_MartaSession_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\AiAssistant\Core\Model\MartaSessionTable */
		static public $dataClass = '\Bitrix\AiAssistant\Core\Model\MartaSessionTable';
	}
}
namespace Bitrix\AiAssistant\Core\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_MartaSession_Result exec()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession fetchObject()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession_Collection fetchCollection()
	 */
	class EO_MartaSession_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession fetchObject()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession_Collection fetchCollection()
	 */
	class EO_MartaSession_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession createObject($setDefaultValues = true)
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession_Collection createCollection()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession wakeUpObject($row)
	 * @method \Bitrix\AiAssistant\Core\Model\EO_MartaSession_Collection wakeUpCollection($rows)
	 */
	class EO_MartaSession_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\AiAssistant\Core\Model\MessageParamsTable:aiassistant/lib/core/model/messageparamstable.php */
namespace Bitrix\AiAssistant\Core\Model {
	/**
	 * MessageParams
	 * @see \Bitrix\AiAssistant\Core\Model\MessageParamsTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getChatId()
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams setChatId(\int|\Bitrix\Main\DB\SqlExpression $chatId)
	 * @method bool hasChatId()
	 * @method bool isChatIdFilled()
	 * @method bool isChatIdChanged()
	 * @method \int remindActualChatId()
	 * @method \int requireChatId()
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams resetChatId()
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams unsetChatId()
	 * @method \int fillChatId()
	 * @method \string getType()
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams setType(\string|\Bitrix\Main\DB\SqlExpression $type)
	 * @method bool hasType()
	 * @method bool isTypeFilled()
	 * @method bool isTypeChanged()
	 * @method \string remindActualType()
	 * @method \string requireType()
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams resetType()
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams unsetType()
	 * @method \string fillType()
	 * @method array getParams()
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams setParams(array|\Bitrix\Main\DB\SqlExpression $params)
	 * @method bool hasParams()
	 * @method bool isParamsFilled()
	 * @method bool isParamsChanged()
	 * @method array remindActualParams()
	 * @method array requireParams()
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams resetParams()
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams unsetParams()
	 * @method array fillParams()
	 * @method \Bitrix\Main\Type\DateTime getDateCreate()
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams setDateCreate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateCreate)
	 * @method bool hasDateCreate()
	 * @method bool isDateCreateFilled()
	 * @method bool isDateCreateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateCreate()
	 * @method \Bitrix\Main\Type\DateTime requireDateCreate()
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams resetDateCreate()
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams unsetDateCreate()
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
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams set($fieldName, $value)
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams reset($fieldName)
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\AiAssistant\Core\Model\MessageParams wakeUp($data)
	 */
	class EO_MessageParams extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\AiAssistant\Core\Model\MessageParamsTable */
		static public $dataClass = '\Bitrix\AiAssistant\Core\Model\MessageParamsTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\AiAssistant\Core\Model {
	/**
	 * MessagesParams
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getChatIdList()
	 * @method \int[] fillChatId()
	 * @method \string[] getTypeList()
	 * @method \string[] fillType()
	 * @method array[] getParamsList()
	 * @method array[] fillParams()
	 * @method \Bitrix\Main\Type\DateTime[] getDateCreateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateCreate()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\AiAssistant\Core\Model\MessageParams $object)
	 * @method bool has(\Bitrix\AiAssistant\Core\Model\MessageParams $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams getByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams[] getAll()
	 * @method bool remove(\Bitrix\AiAssistant\Core\Model\MessageParams $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\AiAssistant\Core\Model\MessagesParams wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\AiAssistant\Core\Model\MessagesParams merge(?\Bitrix\AiAssistant\Core\Model\MessagesParams $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams|null find(callable $callback)
	 * @method \Bitrix\AiAssistant\Core\Model\MessagesParams filter(callable $callback)
	 */
	class EO_MessageParams_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\AiAssistant\Core\Model\MessageParamsTable */
		static public $dataClass = '\Bitrix\AiAssistant\Core\Model\MessageParamsTable';
	}
}
namespace Bitrix\AiAssistant\Core\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_MessageParams_Result exec()
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams fetchObject()
	 * @method \Bitrix\AiAssistant\Core\Model\MessagesParams fetchCollection()
	 */
	class EO_MessageParams_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams fetchObject()
	 * @method \Bitrix\AiAssistant\Core\Model\MessagesParams fetchCollection()
	 */
	class EO_MessageParams_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams createObject($setDefaultValues = true)
	 * @method \Bitrix\AiAssistant\Core\Model\MessagesParams createCollection()
	 * @method \Bitrix\AiAssistant\Core\Model\MessageParams wakeUpObject($row)
	 * @method \Bitrix\AiAssistant\Core\Model\MessagesParams wakeUpCollection($rows)
	 */
	class EO_MessageParams_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\AiAssistant\Core\Model\QueryUsageTable:aiassistant/lib/core/model/queryusagetable.php */
namespace Bitrix\AiAssistant\Core\Model {
	/**
	 * EO_QueryUsage
	 * @see \Bitrix\AiAssistant\Core\Model\QueryUsageTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getUserId()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage setUserId(\int|\Bitrix\Main\DB\SqlExpression $userId)
	 * @method bool hasUserId()
	 * @method bool isUserIdFilled()
	 * @method bool isUserIdChanged()
	 * @method \int remindActualUserId()
	 * @method \int requireUserId()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage resetUserId()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage unsetUserId()
	 * @method \int fillUserId()
	 * @method \string getUsagePeriod()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage setUsagePeriod(\string|\Bitrix\Main\DB\SqlExpression $usagePeriod)
	 * @method bool hasUsagePeriod()
	 * @method bool isUsagePeriodFilled()
	 * @method bool isUsagePeriodChanged()
	 * @method \string remindActualUsagePeriod()
	 * @method \string requireUsagePeriod()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage resetUsagePeriod()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage unsetUsagePeriod()
	 * @method \string fillUsagePeriod()
	 * @method \int getUsageCount()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage setUsageCount(\int|\Bitrix\Main\DB\SqlExpression $usageCount)
	 * @method bool hasUsageCount()
	 * @method bool isUsageCountFilled()
	 * @method bool isUsageCountChanged()
	 * @method \int remindActualUsageCount()
	 * @method \int requireUsageCount()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage resetUsageCount()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage unsetUsageCount()
	 * @method \int fillUsageCount()
	 * @method \Bitrix\Main\Type\DateTime getDateModify()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage setDateModify(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateModify)
	 * @method bool hasDateModify()
	 * @method bool isDateModifyFilled()
	 * @method bool isDateModifyChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateModify()
	 * @method \Bitrix\Main\Type\DateTime requireDateModify()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage resetDateModify()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage unsetDateModify()
	 * @method \Bitrix\Main\Type\DateTime fillDateModify()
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
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage set($fieldName, $value)
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage reset($fieldName)
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\AiAssistant\Core\Model\EO_QueryUsage wakeUp($data)
	 */
	class EO_QueryUsage extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\AiAssistant\Core\Model\QueryUsageTable */
		static public $dataClass = '\Bitrix\AiAssistant\Core\Model\QueryUsageTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\AiAssistant\Core\Model {
	/**
	 * EO_QueryUsage_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getUserIdList()
	 * @method \int[] fillUserId()
	 * @method \string[] getUsagePeriodList()
	 * @method \string[] fillUsagePeriod()
	 * @method \int[] getUsageCountList()
	 * @method \int[] fillUsageCount()
	 * @method \Bitrix\Main\Type\DateTime[] getDateModifyList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateModify()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\AiAssistant\Core\Model\EO_QueryUsage $object)
	 * @method bool has(\Bitrix\AiAssistant\Core\Model\EO_QueryUsage $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage getByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage[] getAll()
	 * @method bool remove(\Bitrix\AiAssistant\Core\Model\EO_QueryUsage $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\AiAssistant\Core\Model\EO_QueryUsage_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage_Collection merge(?\Bitrix\AiAssistant\Core\Model\EO_QueryUsage_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage|null find(callable $callback)
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage_Collection filter(callable $callback)
	 */
	class EO_QueryUsage_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\AiAssistant\Core\Model\QueryUsageTable */
		static public $dataClass = '\Bitrix\AiAssistant\Core\Model\QueryUsageTable';
	}
}
namespace Bitrix\AiAssistant\Core\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_QueryUsage_Result exec()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage fetchObject()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage_Collection fetchCollection()
	 */
	class EO_QueryUsage_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage fetchObject()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage_Collection fetchCollection()
	 */
	class EO_QueryUsage_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage createObject($setDefaultValues = true)
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage_Collection createCollection()
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage wakeUpObject($row)
	 * @method \Bitrix\AiAssistant\Core\Model\EO_QueryUsage_Collection wakeUpCollection($rows)
	 */
	class EO_QueryUsage_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\AiAssistant\Widget\Model\HintWidgetTable:aiassistant/lib/widget/model/hintwidgettable.php */
namespace Bitrix\AiAssistant\Widget\Model {
	/**
	 * EO_HintWidget
	 * @see \Bitrix\AiAssistant\Widget\Model\HintWidgetTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getUserId()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget setUserId(\int|\Bitrix\Main\DB\SqlExpression $userId)
	 * @method bool hasUserId()
	 * @method bool isUserIdFilled()
	 * @method bool isUserIdChanged()
	 * @method \string getHintId()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget setHintId(\string|\Bitrix\Main\DB\SqlExpression $hintId)
	 * @method bool hasHintId()
	 * @method bool isHintIdFilled()
	 * @method bool isHintIdChanged()
	 * @method \string remindActualHintId()
	 * @method \string requireHintId()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget resetHintId()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget unsetHintId()
	 * @method \string fillHintId()
	 * @method \string getTitle()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget setTitle(\string|\Bitrix\Main\DB\SqlExpression $title)
	 * @method bool hasTitle()
	 * @method bool isTitleFilled()
	 * @method bool isTitleChanged()
	 * @method \string remindActualTitle()
	 * @method \string requireTitle()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget resetTitle()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget unsetTitle()
	 * @method \string fillTitle()
	 * @method \string getContent()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget setContent(\string|\Bitrix\Main\DB\SqlExpression $content)
	 * @method bool hasContent()
	 * @method bool isContentFilled()
	 * @method bool isContentChanged()
	 * @method \string remindActualContent()
	 * @method \string requireContent()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget resetContent()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget unsetContent()
	 * @method \string fillContent()
	 * @method \string getMessage()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget setMessage(\string|\Bitrix\Main\DB\SqlExpression $message)
	 * @method bool hasMessage()
	 * @method bool isMessageFilled()
	 * @method bool isMessageChanged()
	 * @method \string remindActualMessage()
	 * @method \string requireMessage()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget resetMessage()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget unsetMessage()
	 * @method \string fillMessage()
	 * @method \boolean getSkipNotifyMessage()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget setSkipNotifyMessage(\boolean|\Bitrix\Main\DB\SqlExpression $skipNotifyMessage)
	 * @method bool hasSkipNotifyMessage()
	 * @method bool isSkipNotifyMessageFilled()
	 * @method bool isSkipNotifyMessageChanged()
	 * @method \boolean remindActualSkipNotifyMessage()
	 * @method \boolean requireSkipNotifyMessage()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget resetSkipNotifyMessage()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget unsetSkipNotifyMessage()
	 * @method \boolean fillSkipNotifyMessage()
	 * @method \int getTriggerProgressId()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget setTriggerProgressId(\int|\Bitrix\Main\DB\SqlExpression $triggerProgressId)
	 * @method bool hasTriggerProgressId()
	 * @method bool isTriggerProgressIdFilled()
	 * @method bool isTriggerProgressIdChanged()
	 * @method \int remindActualTriggerProgressId()
	 * @method \int requireTriggerProgressId()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget resetTriggerProgressId()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget unsetTriggerProgressId()
	 * @method \int fillTriggerProgressId()
	 * @method \string getScenarioId()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget setScenarioId(\string|\Bitrix\Main\DB\SqlExpression $scenarioId)
	 * @method bool hasScenarioId()
	 * @method bool isScenarioIdFilled()
	 * @method bool isScenarioIdChanged()
	 * @method \string remindActualScenarioId()
	 * @method \string requireScenarioId()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget resetScenarioId()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget unsetScenarioId()
	 * @method \string fillScenarioId()
	 * @method \string getContext()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget setContext(\string|\Bitrix\Main\DB\SqlExpression $context)
	 * @method bool hasContext()
	 * @method bool isContextFilled()
	 * @method bool isContextChanged()
	 * @method \string remindActualContext()
	 * @method \string requireContext()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget resetContext()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget unsetContext()
	 * @method \string fillContext()
	 * @method array getButtons()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget setButtons(array|\Bitrix\Main\DB\SqlExpression $buttons)
	 * @method bool hasButtons()
	 * @method bool isButtonsFilled()
	 * @method bool isButtonsChanged()
	 * @method array remindActualButtons()
	 * @method array requireButtons()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget resetButtons()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget unsetButtons()
	 * @method array fillButtons()
	 * @method \int getTtl()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget setTtl(\int|\Bitrix\Main\DB\SqlExpression $ttl)
	 * @method bool hasTtl()
	 * @method bool isTtlFilled()
	 * @method bool isTtlChanged()
	 * @method \int remindActualTtl()
	 * @method \int requireTtl()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget resetTtl()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget unsetTtl()
	 * @method \int fillTtl()
	 * @method \Bitrix\Main\Type\DateTime getCreatedAt()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget setCreatedAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $createdAt)
	 * @method bool hasCreatedAt()
	 * @method bool isCreatedAtFilled()
	 * @method bool isCreatedAtChanged()
	 * @method \Bitrix\Main\Type\DateTime getExpiresAt()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget setExpiresAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $expiresAt)
	 * @method bool hasExpiresAt()
	 * @method bool isExpiresAtFilled()
	 * @method bool isExpiresAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualExpiresAt()
	 * @method \Bitrix\Main\Type\DateTime requireExpiresAt()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget resetExpiresAt()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget unsetExpiresAt()
	 * @method \Bitrix\Main\Type\DateTime fillExpiresAt()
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
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget set($fieldName, $value)
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget reset($fieldName)
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\AiAssistant\Widget\Model\EO_HintWidget wakeUp($data)
	 */
	class EO_HintWidget extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\AiAssistant\Widget\Model\HintWidgetTable */
		static public $dataClass = '\Bitrix\AiAssistant\Widget\Model\HintWidgetTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\AiAssistant\Widget\Model {
	/**
	 * EO_HintWidget_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getUserIdList()
	 * @method \string[] getHintIdList()
	 * @method \string[] fillHintId()
	 * @method \string[] getTitleList()
	 * @method \string[] fillTitle()
	 * @method \string[] getContentList()
	 * @method \string[] fillContent()
	 * @method \string[] getMessageList()
	 * @method \string[] fillMessage()
	 * @method \boolean[] getSkipNotifyMessageList()
	 * @method \boolean[] fillSkipNotifyMessage()
	 * @method \int[] getTriggerProgressIdList()
	 * @method \int[] fillTriggerProgressId()
	 * @method \string[] getScenarioIdList()
	 * @method \string[] fillScenarioId()
	 * @method \string[] getContextList()
	 * @method \string[] fillContext()
	 * @method array[] getButtonsList()
	 * @method array[] fillButtons()
	 * @method \int[] getTtlList()
	 * @method \int[] fillTtl()
	 * @method \Bitrix\Main\Type\DateTime[] getCreatedAtList()
	 * @method \Bitrix\Main\Type\DateTime[] getExpiresAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillExpiresAt()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\AiAssistant\Widget\Model\EO_HintWidget $object)
	 * @method bool has(\Bitrix\AiAssistant\Widget\Model\EO_HintWidget $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget getByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget[] getAll()
	 * @method bool remove(\Bitrix\AiAssistant\Widget\Model\EO_HintWidget $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\AiAssistant\Widget\Model\EO_HintWidget_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget_Collection merge(?\Bitrix\AiAssistant\Widget\Model\EO_HintWidget_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget|null find(callable $callback)
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget_Collection filter(callable $callback)
	 */
	class EO_HintWidget_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\AiAssistant\Widget\Model\HintWidgetTable */
		static public $dataClass = '\Bitrix\AiAssistant\Widget\Model\HintWidgetTable';
	}
}
namespace Bitrix\AiAssistant\Widget\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_HintWidget_Result exec()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget fetchObject()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget_Collection fetchCollection()
	 */
	class EO_HintWidget_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget fetchObject()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget_Collection fetchCollection()
	 */
	class EO_HintWidget_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget createObject($setDefaultValues = true)
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget_Collection createCollection()
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget wakeUpObject($row)
	 * @method \Bitrix\AiAssistant\Widget\Model\EO_HintWidget_Collection wakeUpCollection($rows)
	 */
	class EO_HintWidget_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\AiAssistant\RemoteMcp\Model\McpAuthSharingTable:aiassistant/lib/remotemcp/model/mcpauthsharingtable.php */
namespace Bitrix\AiAssistant\RemoteMcp\Model {
	/**
	 * EO_McpAuthSharing
	 * @see \Bitrix\AiAssistant\RemoteMcp\Model\McpAuthSharingTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getOwnerUserAuthId()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing setOwnerUserAuthId(\int|\Bitrix\Main\DB\SqlExpression $ownerUserAuthId)
	 * @method bool hasOwnerUserAuthId()
	 * @method bool isOwnerUserAuthIdFilled()
	 * @method bool isOwnerUserAuthIdChanged()
	 * @method \int remindActualOwnerUserAuthId()
	 * @method \int requireOwnerUserAuthId()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing resetOwnerUserAuthId()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing unsetOwnerUserAuthId()
	 * @method \int fillOwnerUserAuthId()
	 * @method \string getEntityType()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing setEntityType(\string|\Bitrix\Main\DB\SqlExpression $entityType)
	 * @method bool hasEntityType()
	 * @method bool isEntityTypeFilled()
	 * @method bool isEntityTypeChanged()
	 * @method \string remindActualEntityType()
	 * @method \string requireEntityType()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing resetEntityType()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing unsetEntityType()
	 * @method \string fillEntityType()
	 * @method \int getEntityId()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing setEntityId(\int|\Bitrix\Main\DB\SqlExpression $entityId)
	 * @method bool hasEntityId()
	 * @method bool isEntityIdFilled()
	 * @method bool isEntityIdChanged()
	 * @method \int remindActualEntityId()
	 * @method \int requireEntityId()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing resetEntityId()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing unsetEntityId()
	 * @method \int fillEntityId()
	 * @method \Bitrix\Main\Type\DateTime getCreatedAt()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing setCreatedAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $createdAt)
	 * @method bool hasCreatedAt()
	 * @method bool isCreatedAtFilled()
	 * @method bool isCreatedAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualCreatedAt()
	 * @method \Bitrix\Main\Type\DateTime requireCreatedAt()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing resetCreatedAt()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing unsetCreatedAt()
	 * @method \Bitrix\Main\Type\DateTime fillCreatedAt()
	 * @method \Bitrix\Main\Type\DateTime getUpdatedAt()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing setUpdatedAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $updatedAt)
	 * @method bool hasUpdatedAt()
	 * @method bool isUpdatedAtFilled()
	 * @method bool isUpdatedAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualUpdatedAt()
	 * @method \Bitrix\Main\Type\DateTime requireUpdatedAt()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing resetUpdatedAt()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing unsetUpdatedAt()
	 * @method \Bitrix\Main\Type\DateTime fillUpdatedAt()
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
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing set($fieldName, $value)
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing reset($fieldName)
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing wakeUp($data)
	 */
	class EO_McpAuthSharing extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\AiAssistant\RemoteMcp\Model\McpAuthSharingTable */
		static public $dataClass = '\Bitrix\AiAssistant\RemoteMcp\Model\McpAuthSharingTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\AiAssistant\RemoteMcp\Model {
	/**
	 * EO_McpAuthSharing_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getOwnerUserAuthIdList()
	 * @method \int[] fillOwnerUserAuthId()
	 * @method \string[] getEntityTypeList()
	 * @method \string[] fillEntityType()
	 * @method \int[] getEntityIdList()
	 * @method \int[] fillEntityId()
	 * @method \Bitrix\Main\Type\DateTime[] getCreatedAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillCreatedAt()
	 * @method \Bitrix\Main\Type\DateTime[] getUpdatedAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillUpdatedAt()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing $object)
	 * @method bool has(\Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing getByPrimary($primary)
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing[] getAll()
	 * @method bool remove(\Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing_Collection merge(?\Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing|null find(callable $callback)
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing_Collection filter(callable $callback)
	 */
	class EO_McpAuthSharing_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\AiAssistant\RemoteMcp\Model\McpAuthSharingTable */
		static public $dataClass = '\Bitrix\AiAssistant\RemoteMcp\Model\McpAuthSharingTable';
	}
}
namespace Bitrix\AiAssistant\RemoteMcp\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_McpAuthSharing_Result exec()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing fetchObject()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing_Collection fetchCollection()
	 */
	class EO_McpAuthSharing_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing fetchObject()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing_Collection fetchCollection()
	 */
	class EO_McpAuthSharing_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing createObject($setDefaultValues = true)
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing_Collection createCollection()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing wakeUpObject($row)
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpAuthSharing_Collection wakeUpCollection($rows)
	 */
	class EO_McpAuthSharing_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\AiAssistant\RemoteMcp\Model\McpServerTable:aiassistant/lib/remotemcp/model/mcpservertable.php */
namespace Bitrix\AiAssistant\RemoteMcp\Model {
	/**
	 * EO_McpServer
	 * @see \Bitrix\AiAssistant\RemoteMcp\Model\McpServerTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \string getName()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer setName(\string|\Bitrix\Main\DB\SqlExpression $name)
	 * @method bool hasName()
	 * @method bool isNameFilled()
	 * @method bool isNameChanged()
	 * @method \string remindActualName()
	 * @method \string requireName()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer resetName()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer unsetName()
	 * @method \string fillName()
	 * @method \string getDescription()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer setDescription(\string|\Bitrix\Main\DB\SqlExpression $description)
	 * @method bool hasDescription()
	 * @method bool isDescriptionFilled()
	 * @method bool isDescriptionChanged()
	 * @method \string remindActualDescription()
	 * @method \string requireDescription()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer resetDescription()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer unsetDescription()
	 * @method \string fillDescription()
	 * @method \string getServerUrl()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer setServerUrl(\string|\Bitrix\Main\DB\SqlExpression $serverUrl)
	 * @method bool hasServerUrl()
	 * @method bool isServerUrlFilled()
	 * @method bool isServerUrlChanged()
	 * @method \string remindActualServerUrl()
	 * @method \string requireServerUrl()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer resetServerUrl()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer unsetServerUrl()
	 * @method \string fillServerUrl()
	 * @method \string getTransportType()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer setTransportType(\string|\Bitrix\Main\DB\SqlExpression $transportType)
	 * @method bool hasTransportType()
	 * @method bool isTransportTypeFilled()
	 * @method bool isTransportTypeChanged()
	 * @method \string remindActualTransportType()
	 * @method \string requireTransportType()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer resetTransportType()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer unsetTransportType()
	 * @method \string fillTransportType()
	 * @method \string getAuthType()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer setAuthType(\string|\Bitrix\Main\DB\SqlExpression $authType)
	 * @method bool hasAuthType()
	 * @method bool isAuthTypeFilled()
	 * @method bool isAuthTypeChanged()
	 * @method \string remindActualAuthType()
	 * @method \string requireAuthType()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer resetAuthType()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer unsetAuthType()
	 * @method \string fillAuthType()
	 * @method array getCapabilities()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer setCapabilities(array|\Bitrix\Main\DB\SqlExpression $capabilities)
	 * @method bool hasCapabilities()
	 * @method bool isCapabilitiesFilled()
	 * @method bool isCapabilitiesChanged()
	 * @method array remindActualCapabilities()
	 * @method array requireCapabilities()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer resetCapabilities()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer unsetCapabilities()
	 * @method array fillCapabilities()
	 * @method null|\string getInternalCode()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer setInternalCode(null|\string|\Bitrix\Main\DB\SqlExpression $internalCode)
	 * @method bool hasInternalCode()
	 * @method bool isInternalCodeFilled()
	 * @method bool isInternalCodeChanged()
	 * @method null|\string remindActualInternalCode()
	 * @method null|\string requireInternalCode()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer resetInternalCode()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer unsetInternalCode()
	 * @method null|\string fillInternalCode()
	 * @method \boolean getIsActive()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer setIsActive(\boolean|\Bitrix\Main\DB\SqlExpression $isActive)
	 * @method bool hasIsActive()
	 * @method bool isIsActiveFilled()
	 * @method bool isIsActiveChanged()
	 * @method \boolean remindActualIsActive()
	 * @method \boolean requireIsActive()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer resetIsActive()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer unsetIsActive()
	 * @method \boolean fillIsActive()
	 * @method \string getSourceType()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer setSourceType(\string|\Bitrix\Main\DB\SqlExpression $sourceType)
	 * @method bool hasSourceType()
	 * @method bool isSourceTypeFilled()
	 * @method bool isSourceTypeChanged()
	 * @method \string remindActualSourceType()
	 * @method \string requireSourceType()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer resetSourceType()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer unsetSourceType()
	 * @method \string fillSourceType()
	 * @method \string getProvider()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer setProvider(\string|\Bitrix\Main\DB\SqlExpression $provider)
	 * @method bool hasProvider()
	 * @method bool isProviderFilled()
	 * @method bool isProviderChanged()
	 * @method \string remindActualProvider()
	 * @method \string requireProvider()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer resetProvider()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer unsetProvider()
	 * @method \string fillProvider()
	 * @method \string getIconUrl()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer setIconUrl(\string|\Bitrix\Main\DB\SqlExpression $iconUrl)
	 * @method bool hasIconUrl()
	 * @method bool isIconUrlFilled()
	 * @method bool isIconUrlChanged()
	 * @method \string remindActualIconUrl()
	 * @method \string requireIconUrl()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer resetIconUrl()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer unsetIconUrl()
	 * @method \string fillIconUrl()
	 * @method \int getMarketAppId()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer setMarketAppId(\int|\Bitrix\Main\DB\SqlExpression $marketAppId)
	 * @method bool hasMarketAppId()
	 * @method bool isMarketAppIdFilled()
	 * @method bool isMarketAppIdChanged()
	 * @method \int remindActualMarketAppId()
	 * @method \int requireMarketAppId()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer resetMarketAppId()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer unsetMarketAppId()
	 * @method \int fillMarketAppId()
	 * @method \int getCreatedBy()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer setCreatedBy(\int|\Bitrix\Main\DB\SqlExpression $createdBy)
	 * @method bool hasCreatedBy()
	 * @method bool isCreatedByFilled()
	 * @method bool isCreatedByChanged()
	 * @method \int remindActualCreatedBy()
	 * @method \int requireCreatedBy()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer resetCreatedBy()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer unsetCreatedBy()
	 * @method \int fillCreatedBy()
	 * @method \Bitrix\Main\Type\DateTime getCreatedAt()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer setCreatedAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $createdAt)
	 * @method bool hasCreatedAt()
	 * @method bool isCreatedAtFilled()
	 * @method bool isCreatedAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualCreatedAt()
	 * @method \Bitrix\Main\Type\DateTime requireCreatedAt()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer resetCreatedAt()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer unsetCreatedAt()
	 * @method \Bitrix\Main\Type\DateTime fillCreatedAt()
	 * @method \Bitrix\Main\Type\DateTime getUpdatedAt()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer setUpdatedAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $updatedAt)
	 * @method bool hasUpdatedAt()
	 * @method bool isUpdatedAtFilled()
	 * @method bool isUpdatedAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualUpdatedAt()
	 * @method \Bitrix\Main\Type\DateTime requireUpdatedAt()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer resetUpdatedAt()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer unsetUpdatedAt()
	 * @method \Bitrix\Main\Type\DateTime fillUpdatedAt()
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
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer set($fieldName, $value)
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer reset($fieldName)
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer wakeUp($data)
	 */
	class EO_McpServer extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\AiAssistant\RemoteMcp\Model\McpServerTable */
		static public $dataClass = '\Bitrix\AiAssistant\RemoteMcp\Model\McpServerTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\AiAssistant\RemoteMcp\Model {
	/**
	 * EO_McpServer_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \string[] getNameList()
	 * @method \string[] fillName()
	 * @method \string[] getDescriptionList()
	 * @method \string[] fillDescription()
	 * @method \string[] getServerUrlList()
	 * @method \string[] fillServerUrl()
	 * @method \string[] getTransportTypeList()
	 * @method \string[] fillTransportType()
	 * @method \string[] getAuthTypeList()
	 * @method \string[] fillAuthType()
	 * @method array[] getCapabilitiesList()
	 * @method array[] fillCapabilities()
	 * @method null|\string[] getInternalCodeList()
	 * @method null|\string[] fillInternalCode()
	 * @method \boolean[] getIsActiveList()
	 * @method \boolean[] fillIsActive()
	 * @method \string[] getSourceTypeList()
	 * @method \string[] fillSourceType()
	 * @method \string[] getProviderList()
	 * @method \string[] fillProvider()
	 * @method \string[] getIconUrlList()
	 * @method \string[] fillIconUrl()
	 * @method \int[] getMarketAppIdList()
	 * @method \int[] fillMarketAppId()
	 * @method \int[] getCreatedByList()
	 * @method \int[] fillCreatedBy()
	 * @method \Bitrix\Main\Type\DateTime[] getCreatedAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillCreatedAt()
	 * @method \Bitrix\Main\Type\DateTime[] getUpdatedAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillUpdatedAt()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer $object)
	 * @method bool has(\Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer getByPrimary($primary)
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer[] getAll()
	 * @method bool remove(\Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer_Collection merge(?\Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer|null find(callable $callback)
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer_Collection filter(callable $callback)
	 */
	class EO_McpServer_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\AiAssistant\RemoteMcp\Model\McpServerTable */
		static public $dataClass = '\Bitrix\AiAssistant\RemoteMcp\Model\McpServerTable';
	}
}
namespace Bitrix\AiAssistant\RemoteMcp\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_McpServer_Result exec()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer fetchObject()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer_Collection fetchCollection()
	 */
	class EO_McpServer_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer fetchObject()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer_Collection fetchCollection()
	 */
	class EO_McpServer_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer createObject($setDefaultValues = true)
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer_Collection createCollection()
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer wakeUpObject($row)
	 * @method \Bitrix\AiAssistant\RemoteMcp\Model\EO_McpServer_Collection wakeUpCollection($rows)
	 */
	class EO_McpServer_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\AiAssistant\Model\JwtRevocationTable:aiassistant/lib/model/jwtrevocationtable.php */
namespace Bitrix\AiAssistant\Model {
	/**
	 * JwtRevocation
	 * @see \Bitrix\AiAssistant\Model\JwtRevocationTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \string getHash()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation setHash(\string|\Bitrix\Main\DB\SqlExpression $hash)
	 * @method bool hasHash()
	 * @method bool isHashFilled()
	 * @method bool isHashChanged()
	 * @method \string getAud()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation setAud(\string|\Bitrix\Main\DB\SqlExpression $aud)
	 * @method bool hasAud()
	 * @method bool isAudFilled()
	 * @method bool isAudChanged()
	 * @method \string remindActualAud()
	 * @method \string requireAud()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation resetAud()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation unsetAud()
	 * @method \string fillAud()
	 * @method \int getPuid()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation setPuid(\int|\Bitrix\Main\DB\SqlExpression $puid)
	 * @method bool hasPuid()
	 * @method bool isPuidFilled()
	 * @method bool isPuidChanged()
	 * @method \int remindActualPuid()
	 * @method \int requirePuid()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation resetPuid()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation unsetPuid()
	 * @method \int fillPuid()
	 * @method \int getIat()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation setIat(\int|\Bitrix\Main\DB\SqlExpression $iat)
	 * @method bool hasIat()
	 * @method bool isIatFilled()
	 * @method bool isIatChanged()
	 * @method \int remindActualIat()
	 * @method \int requireIat()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation resetIat()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation unsetIat()
	 * @method \int fillIat()
	 * @method \int getExp()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation setExp(\int|\Bitrix\Main\DB\SqlExpression $exp)
	 * @method bool hasExp()
	 * @method bool isExpFilled()
	 * @method bool isExpChanged()
	 * @method \int remindActualExp()
	 * @method \int requireExp()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation resetExp()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation unsetExp()
	 * @method \int fillExp()
	 * @method \Bitrix\Main\Type\DateTime getDateCreate()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation setDateCreate(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $dateCreate)
	 * @method bool hasDateCreate()
	 * @method bool isDateCreateFilled()
	 * @method bool isDateCreateChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualDateCreate()
	 * @method \Bitrix\Main\Type\DateTime requireDateCreate()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation resetDateCreate()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation unsetDateCreate()
	 * @method \Bitrix\Main\Type\DateTime fillDateCreate()
	 * @method \Bitrix\Main\Type\DateTime getExpiresAt()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation setExpiresAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $expiresAt)
	 * @method bool hasExpiresAt()
	 * @method bool isExpiresAtFilled()
	 * @method bool isExpiresAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualExpiresAt()
	 * @method \Bitrix\Main\Type\DateTime requireExpiresAt()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation resetExpiresAt()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation unsetExpiresAt()
	 * @method \Bitrix\Main\Type\DateTime fillExpiresAt()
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
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation set($fieldName, $value)
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation reset($fieldName)
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\AiAssistant\Model\JwtRevocation wakeUp($data)
	 */
	class EO_JwtRevocation extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\AiAssistant\Model\JwtRevocationTable */
		static public $dataClass = '\Bitrix\AiAssistant\Model\JwtRevocationTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\AiAssistant\Model {
	/**
	 * EO_JwtRevocation_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \string[] getHashList()
	 * @method \string[] getAudList()
	 * @method \string[] fillAud()
	 * @method \int[] getPuidList()
	 * @method \int[] fillPuid()
	 * @method \int[] getIatList()
	 * @method \int[] fillIat()
	 * @method \int[] getExpList()
	 * @method \int[] fillExp()
	 * @method \Bitrix\Main\Type\DateTime[] getDateCreateList()
	 * @method \Bitrix\Main\Type\DateTime[] fillDateCreate()
	 * @method \Bitrix\Main\Type\DateTime[] getExpiresAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillExpiresAt()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\AiAssistant\Model\JwtRevocation $object)
	 * @method bool has(\Bitrix\AiAssistant\Model\JwtRevocation $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation getByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation[] getAll()
	 * @method bool remove(\Bitrix\AiAssistant\Model\JwtRevocation $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\AiAssistant\Model\EO_JwtRevocation_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\AiAssistant\Model\EO_JwtRevocation_Collection merge(?\Bitrix\AiAssistant\Model\EO_JwtRevocation_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation|null find(callable $callback)
	 * @method \Bitrix\AiAssistant\Model\EO_JwtRevocation_Collection filter(callable $callback)
	 */
	class EO_JwtRevocation_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\AiAssistant\Model\JwtRevocationTable */
		static public $dataClass = '\Bitrix\AiAssistant\Model\JwtRevocationTable';
	}
}
namespace Bitrix\AiAssistant\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_JwtRevocation_Result exec()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation fetchObject()
	 * @method \Bitrix\AiAssistant\Model\EO_JwtRevocation_Collection fetchCollection()
	 */
	class EO_JwtRevocation_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation fetchObject()
	 * @method \Bitrix\AiAssistant\Model\EO_JwtRevocation_Collection fetchCollection()
	 */
	class EO_JwtRevocation_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation createObject($setDefaultValues = true)
	 * @method \Bitrix\AiAssistant\Model\EO_JwtRevocation_Collection createCollection()
	 * @method \Bitrix\AiAssistant\Model\JwtRevocation wakeUpObject($row)
	 * @method \Bitrix\AiAssistant\Model\EO_JwtRevocation_Collection wakeUpCollection($rows)
	 */
	class EO_JwtRevocation_Entity extends \Bitrix\Main\ORM\Entity {}
}
/* ORMENTITYANNOTATION:Bitrix\AiAssistant\Model\LogTable:aiassistant/lib/model/logtable.php */
namespace Bitrix\AiAssistant\Model {
	/**
	 * EO_Log
	 * @see \Bitrix\AiAssistant\Model\LogTable
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int getId()
	 * @method \Bitrix\AiAssistant\Model\EO_Log setId(\int|\Bitrix\Main\DB\SqlExpression $id)
	 * @method bool hasId()
	 * @method bool isIdFilled()
	 * @method bool isIdChanged()
	 * @method \int getUserId()
	 * @method \Bitrix\AiAssistant\Model\EO_Log setUserId(\int|\Bitrix\Main\DB\SqlExpression $userId)
	 * @method bool hasUserId()
	 * @method bool isUserIdFilled()
	 * @method bool isUserIdChanged()
	 * @method \int remindActualUserId()
	 * @method \int requireUserId()
	 * @method \Bitrix\AiAssistant\Model\EO_Log resetUserId()
	 * @method \Bitrix\AiAssistant\Model\EO_Log unsetUserId()
	 * @method \int fillUserId()
	 * @method \string getLogType()
	 * @method \Bitrix\AiAssistant\Model\EO_Log setLogType(\string|\Bitrix\Main\DB\SqlExpression $logType)
	 * @method bool hasLogType()
	 * @method bool isLogTypeFilled()
	 * @method bool isLogTypeChanged()
	 * @method \string remindActualLogType()
	 * @method \string requireLogType()
	 * @method \Bitrix\AiAssistant\Model\EO_Log resetLogType()
	 * @method \Bitrix\AiAssistant\Model\EO_Log unsetLogType()
	 * @method \string fillLogType()
	 * @method \string getEntityType()
	 * @method \Bitrix\AiAssistant\Model\EO_Log setEntityType(\string|\Bitrix\Main\DB\SqlExpression $entityType)
	 * @method bool hasEntityType()
	 * @method bool isEntityTypeFilled()
	 * @method bool isEntityTypeChanged()
	 * @method \string remindActualEntityType()
	 * @method \string requireEntityType()
	 * @method \Bitrix\AiAssistant\Model\EO_Log resetEntityType()
	 * @method \Bitrix\AiAssistant\Model\EO_Log unsetEntityType()
	 * @method \string fillEntityType()
	 * @method \int getEntityId()
	 * @method \Bitrix\AiAssistant\Model\EO_Log setEntityId(\int|\Bitrix\Main\DB\SqlExpression $entityId)
	 * @method bool hasEntityId()
	 * @method bool isEntityIdFilled()
	 * @method bool isEntityIdChanged()
	 * @method \int remindActualEntityId()
	 * @method \int requireEntityId()
	 * @method \Bitrix\AiAssistant\Model\EO_Log resetEntityId()
	 * @method \Bitrix\AiAssistant\Model\EO_Log unsetEntityId()
	 * @method \int fillEntityId()
	 * @method array getData()
	 * @method \Bitrix\AiAssistant\Model\EO_Log setData(array|\Bitrix\Main\DB\SqlExpression $data)
	 * @method bool hasData()
	 * @method bool isDataFilled()
	 * @method bool isDataChanged()
	 * @method array remindActualData()
	 * @method array requireData()
	 * @method \Bitrix\AiAssistant\Model\EO_Log resetData()
	 * @method \Bitrix\AiAssistant\Model\EO_Log unsetData()
	 * @method array fillData()
	 * @method \Bitrix\Main\Type\DateTime getCreatedAt()
	 * @method \Bitrix\AiAssistant\Model\EO_Log setCreatedAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $createdAt)
	 * @method bool hasCreatedAt()
	 * @method bool isCreatedAtFilled()
	 * @method bool isCreatedAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualCreatedAt()
	 * @method \Bitrix\Main\Type\DateTime requireCreatedAt()
	 * @method \Bitrix\AiAssistant\Model\EO_Log resetCreatedAt()
	 * @method \Bitrix\AiAssistant\Model\EO_Log unsetCreatedAt()
	 * @method \Bitrix\Main\Type\DateTime fillCreatedAt()
	 * @method \Bitrix\Main\Type\DateTime getUpdatedAt()
	 * @method \Bitrix\AiAssistant\Model\EO_Log setUpdatedAt(\Bitrix\Main\Type\DateTime|\Bitrix\Main\DB\SqlExpression $updatedAt)
	 * @method bool hasUpdatedAt()
	 * @method bool isUpdatedAtFilled()
	 * @method bool isUpdatedAtChanged()
	 * @method \Bitrix\Main\Type\DateTime remindActualUpdatedAt()
	 * @method \Bitrix\Main\Type\DateTime requireUpdatedAt()
	 * @method \Bitrix\AiAssistant\Model\EO_Log resetUpdatedAt()
	 * @method \Bitrix\AiAssistant\Model\EO_Log unsetUpdatedAt()
	 * @method \Bitrix\Main\Type\DateTime fillUpdatedAt()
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
	 * @method \Bitrix\AiAssistant\Model\EO_Log set($fieldName, $value)
	 * @method \Bitrix\AiAssistant\Model\EO_Log reset($fieldName)
	 * @method \Bitrix\AiAssistant\Model\EO_Log unset($fieldName)
	 * @method void addTo($fieldName, $value)
	 * @method void removeFrom($fieldName, $value)
	 * @method void removeAll($fieldName)
	 * @method \Bitrix\Main\ORM\Data\Result delete()
	 * @method mixed fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method mixed[] collectValues($valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL)
	 * @method \Bitrix\Main\ORM\Data\AddResult|\Bitrix\Main\ORM\Data\UpdateResult|\Bitrix\Main\ORM\Data\Result save()
	 * @method static \Bitrix\AiAssistant\Model\EO_Log wakeUp($data)
	 */
	class EO_Log extends \Bitrix\Main\ORM\Objectify\EntityObject {
		/* @var \Bitrix\AiAssistant\Model\LogTable */
		static public $dataClass = '\Bitrix\AiAssistant\Model\LogTable';
		/**
		 * @param bool|array $setDefaultValues
		 */
		public function __construct($setDefaultValues = true) {}
	}
}
namespace Bitrix\AiAssistant\Model {
	/**
	 * EO_Log_Collection
	 *
	 * Custom methods:
	 * ---------------
	 *
	 * @method \int[] getIdList()
	 * @method \int[] getUserIdList()
	 * @method \int[] fillUserId()
	 * @method \string[] getLogTypeList()
	 * @method \string[] fillLogType()
	 * @method \string[] getEntityTypeList()
	 * @method \string[] fillEntityType()
	 * @method \int[] getEntityIdList()
	 * @method \int[] fillEntityId()
	 * @method array[] getDataList()
	 * @method array[] fillData()
	 * @method \Bitrix\Main\Type\DateTime[] getCreatedAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillCreatedAt()
	 * @method \Bitrix\Main\Type\DateTime[] getUpdatedAtList()
	 * @method \Bitrix\Main\Type\DateTime[] fillUpdatedAt()
	 *
	 * Common methods:
	 * ---------------
	 *
	 * @property-read \Bitrix\Main\ORM\Entity $entity
	 * @method void add(\Bitrix\AiAssistant\Model\EO_Log $object)
	 * @method bool has(\Bitrix\AiAssistant\Model\EO_Log $object)
	 * @method bool hasByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Model\EO_Log getByPrimary($primary)
	 * @method \Bitrix\AiAssistant\Model\EO_Log[] getAll()
	 * @method bool remove(\Bitrix\AiAssistant\Model\EO_Log $object)
	 * @method void removeByPrimary($primary)
	 * @method array|\Bitrix\Main\ORM\Objectify\Collection|null fill($fields = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL) flag or array of field names
	 * @method static \Bitrix\AiAssistant\Model\EO_Log_Collection wakeUp($data)
	 * @method \Bitrix\Main\ORM\Data\Result save($ignoreEvents = false)
	 * @method void offsetSet() ArrayAccess
	 * @method void offsetExists() ArrayAccess
	 * @method void offsetUnset() ArrayAccess
	 * @method void offsetGet() ArrayAccess
	 * @method void rewind() Iterator
	 * @method \Bitrix\AiAssistant\Model\EO_Log current() Iterator
	 * @method mixed key() Iterator
	 * @method void next() Iterator
	 * @method bool valid() Iterator
	 * @method int count() Countable
	 * @method \Bitrix\AiAssistant\Model\EO_Log_Collection merge(?\Bitrix\AiAssistant\Model\EO_Log_Collection $collection)
	 * @method bool isEmpty()
	 * @method array collectValues(int $valuesType = \Bitrix\Main\ORM\Objectify\Values::ALL, int $fieldsMask = \Bitrix\Main\ORM\Fields\FieldTypeMask::ALL, bool $recursive = false)
	 * @method \Bitrix\AiAssistant\Model\EO_Log|null find(callable $callback)
	 * @method \Bitrix\AiAssistant\Model\EO_Log_Collection filter(callable $callback)
	 */
	class EO_Log_Collection extends \Bitrix\Main\ORM\Objectify\Collection implements \ArrayAccess, \Iterator, \Countable {
		/* @var \Bitrix\AiAssistant\Model\LogTable */
		static public $dataClass = '\Bitrix\AiAssistant\Model\LogTable';
	}
}
namespace Bitrix\AiAssistant\Model {
	/**
	 * Common methods:
	 * ---------------
	 *
	 * @method EO_Log_Result exec()
	 * @method \Bitrix\AiAssistant\Model\EO_Log fetchObject()
	 * @method \Bitrix\AiAssistant\Model\EO_Log_Collection fetchCollection()
	 */
	class EO_Log_Query extends \Bitrix\Main\ORM\Query\Query {}
	/**
	 * @method \Bitrix\AiAssistant\Model\EO_Log fetchObject()
	 * @method \Bitrix\AiAssistant\Model\EO_Log_Collection fetchCollection()
	 */
	class EO_Log_Result extends \Bitrix\Main\ORM\Query\Result {}
	/**
	 * @method \Bitrix\AiAssistant\Model\EO_Log createObject($setDefaultValues = true)
	 * @method \Bitrix\AiAssistant\Model\EO_Log_Collection createCollection()
	 * @method \Bitrix\AiAssistant\Model\EO_Log wakeUpObject($row)
	 * @method \Bitrix\AiAssistant\Model\EO_Log_Collection wakeUpCollection($rows)
	 */
	class EO_Log_Entity extends \Bitrix\Main\ORM\Entity {}
}