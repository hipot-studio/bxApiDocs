<?php
/**
 * 
 * Класс-контейнер событий модуля <b>learning</b>
 * 
 * События, отправляемые через CLearnHelper::FireEvent(), получают один аргумент по значению. Результат этих обработчиков игнорируется.
 *
 * @link https://dev.1c-bitrix.ru/api_help/learning/events.php
 */
class _CEventsLearning {
	/**
	 * перед добавлением сертификата
	 * 
	 * <i>Вызывается в методе:</i>
	 * CAllCertification::Add
	 */
	public static function OnBeforeCertificateAdd($arFields){}

	/**
	 * после добавления сертификата
	 * 
	 * <i>Вызывается в методе:</i>
	 * CAllCertification::Add
	 */
	public static function OnAfterCertificateAdd($arFields){}

	/**
	 * перед изменением сертификата
	 * 
	 * <i>Вызывается в методе:</i>
	 * CAllCertification::Update
	 */
	public static function OnBeforeCertificateUpdate($arFields){}

	/**
	 * после изменения сертификата
	 * 
	 * <i>Вызывается в методе:</i>
	 * CAllCertification::Update
	 */
	public static function OnAfterCertificateUpdate($arFields){}

	/**
	 * перед удалением сертификата
	 * 
	 * <i>Вызывается в методе:</i>
	 * CAllCertification::Delete
	 */
	public static function OnBeforeCertificateDelete($ID){}

	/**
	 * после удаления сертификата
	 * 
	 * <i>Вызывается в методе:</i>
	 * CAllCertification::Delete
	 */
	public static function OnAfterCertificateDelete($ID){}

	/**
	 * перед добавлением курса/главы/урока
	 * 
	 * <i>Вызывается в методе:</i>
	 * CLearnLesson::Add
	 */
	public static function OnBeforeLessonAdd(&$arFields){}

	/**
	 * после добавления курса/главы/урока
	 * 
	 * <i>Вызывается в методе:</i>
	 * CLearnLesson::Add
	 */
	public static function OnAfterLessonAdd(&$arFields){}

	/**
	 * перед изменением курса/главы/урока
	 * 
	 * <i>Вызывается в методе:</i>
	 * CLearnLesson::Update
	 */
	public static function OnBeforeLessonUpdate(&$arFields){}

	/**
	 * после изменения курса/главы/урока
	 * 
	 * <i>Вызывается в методе:</i>
	 * CLearnLesson::Update
	 */
	public static function OnAfterLessonUpdate(&$arFields, $id){}

	/**
	 * перед удалением курса/главы/урока
	 * 
	 * <i>Вызывается в методе:</i>
	 * CLearnLesson::Delete
	 */
	public static function OnBeforeLessonDelete($lessonId){}

	/**
	 * после удаления курса/главы/урока
	 * 
	 * <i>Вызывается в методе:</i>
	 * CLearnLesson::Delete
	 */
	public static function OnAfterLessonDelete($lessonId){}

	/**
	 * перед добавлением учетной записи студента
	 * 
	 * <i>Вызывается в методе:</i>
	 * CStudent::Add
	 */
	public static function OnBeforeStudentAdd($arFields){}

	/**
	 * после добавления учетной записи студента
	 * 
	 * <i>Вызывается в методе:</i>
	 * CStudent::Add
	 */
	public static function OnAfterStudentAdd($arFields){}

	/**
	 * перед изменением учетной записи студента
	 * 
	 * <i>Вызывается в методе:</i>
	 * CStudent::Update
	 */
	public static function OnBeforeStudentUpdate($arFields){}

	/**
	 * после изменения учетной записи студента
	 * 
	 * <i>Вызывается в методе:</i>
	 * CStudent::Update
	 */
	public static function OnAfterStudentUpdate($arFields){}

	/**
	 * перед удалением учетной записи студента
	 * 
	 * <i>Вызывается в методе:</i>
	 * CStudent::Delete
	 */
	public static function OnBeforeStudentDelete($ID){}

	/**
	 * после удаления учетной записи студента
	 * 
	 * <i>Вызывается в методе:</i>
	 * CStudent::Delete
	 */
	public static function OnAfterStudentDelete($ID){}

	/**
	 * перед добавлением теста
	 * 
	 * <i>Вызывается в методе:</i>
	 * CTest::Add
	 */
	public static function OnBeforeTestAdd($arFields){}

	/**
	 * после добавления теста
	 * 
	 * <i>Вызывается в методе:</i>
	 * CTest::Add
	 */
	public static function OnAfterTestAdd($arFields){}

	/**
	 * перед изменением теста
	 * 
	 * <i>Вызывается в методе:</i>
	 * CTest::Update
	 */
	public static function OnBeforeTestUpdate($arFields, $ID){}

	/**
	 * после изменения теста
	 * 
	 * <i>Вызывается в методе:</i>
	 * CTest::Update
	 */
	public static function OnAfterTestUpdate($arFields, $ID){}

	/**
	 * перед удалением теста
	 * 
	 * <i>Вызывается в методе:</i>
	 * CTest::Delete
	 */
	public static function OnBeforeTestDelete($ID){}

	/**
	 * после удаления теста
	 * 
	 * <i>Вызывается в методе:</i>
	 * CTest::Delete
	 */
	public static function OnAfterTestDelete($ID){}

	/**
	 * Перед сертификацией студента. Возврат false отменяет сертификацию.
	 * Источник: classes/general/certification.php.
	 */
	public static function OnBeforeCertificate(&$arFields)
	{
	}

	/**
	 * При проверке завершения курса. Ключи STUDENT_ID, COURSE_ID, CNT_ALL и CNT_COMPLETED. Первый результат строго true или false переопределяет решение.
	 * Источник: classes/general/certification.php.
	 */
	public static function OnCheckCourseCompleted($arEventData)
	{
	}

	/**
	 * После завершения попытки теста.
	 * Источник: classes/general/attempt.php.
	 */
	public static function OnAfterAttemptFinished($ATTEMPT_ID)
	{
	}

	/**
	 * После добавления вопроса.
	 * Источник: classes/general/question.php.
	 */
	public static function OnAfterQuestionAdd($ID, $arFields)
	{
	}

	/**
	 * После обновления вопроса.
	 * Источник: classes/general/question.php.
	 */
	public static function OnAfterQuestionUpdate($ID, $arFields)
	{
	}

	/**
	 * После удаления вопроса. Передаются его прежние данные.
	 * Источник: classes/general/question.php.
	 */
	public static function OnAfterQuestionDelete($ID, $arQuestion)
	{
	}

	/**
	 * Перед добавлением учебной группы. Возврат false отменяет операцию.
	 * Источник: classes/general/group.php.
	 */
	public static function OnBeforeLearningGroupAdd(&$arFields)
	{
	}

	/**
	 * После добавления учебной группы.
	 * Источник: classes/general/group.php.
	 */
	public static function OnAfterLearningGroupAdd($id, &$arFields)
	{
	}

	/**
	 * Перед изменением учебной группы. Возврат false отменяет операцию.
	 * Источник: classes/general/group.php.
	 */
	public static function OnBeforeLearningGroupUpdate($id, &$arFields)
	{
	}

	/**
	 * После изменения учебной группы.
	 * Источник: classes/general/group.php.
	 */
	public static function OnAfterLearningGroupUpdate($id, &$arFields)
	{
	}

	/**
	 * Перед удалением учебной группы. Возврат false отменяет операцию.
	 * Источник: classes/general/group.php.
	 */
	public static function OnBeforeLearningGroupDelete($groupId)
	{
	}

	/**
	 * После удаления учебной группы.
	 * Источник: classes/general/group.php.
	 */
	public static function OnAfterLearningGroupDelete($groupId)
	{
	}

	/**
	 * После добавления участника учебной группы.
	 * Источник: classes/general/groupmember.php.
	 */
	public static function OnAfterLearningGroupMemberAdd(&$arFields)
	{
	}
}
