<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Задача синхронизации расписания экзаменов с итоговыми тестами
 * ИСПРАВЛЕННАЯ ВЕРСИЯ 3.0 - с улучшенной поддержкой множественных дат и групп
 * 
 * @package    local_schedule_sync
 * @copyright  2024 Your Institution
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_schedule_sync\task;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/mod/quiz/lib.php');

/**
 * Задача синхронизации расписания экзаменов с итоговыми тестами
 * ИСПРАВЛЕННАЯ ВЕРСИЯ 3.0 - улучшенная поддержка множественных дат и групп
 * 
 * @package    local_schedule_sync
 * @copyright  2024 Your Institution
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class schedule_sync extends \core\task\scheduled_task {

    /**
     * Получить название задачи (показывается в админке)
     * @return string
     */
    public function get_name() {
        return get_string('schedule_sync', 'local_schedule_sync');
    }

    /**
     * Выполнить задачу синхронизации
     * МАКСИМАЛЬНАЯ ОТЛАДКА КАЖДОГО ШАГА
     */
    public function execute() {
        global $DB, $CFG;
        
        $starttime = microtime(true);
        $predbqueries = $DB->perf_get_queries();
        
        mtrace('===============================================================================');
        mtrace('                    НАЧАЛО СИНХРОНИЗАЦИИ РАСПИСАНИЯ ЭКЗАМЕНОВ');
        mtrace('===============================================================================');
        mtrace('Время старта: ' . date('Y-m-d H:i:s'));
        mtrace('Начальное использование памяти: ' . $this->format_bytes(memory_get_usage()));
        mtrace('Лимит памяти: ' . ini_get('memory_limit'));
        mtrace('Лимит времени: ' . ini_get('max_execution_time'));
        mtrace('');
        
        try {
            // ЭТАП 1: НАСТРОЙКА ЛИМИТОВ
            mtrace('--- ЭТАП 1: Настройка лимитов ---');
            $this->setup_limits();
            mtrace('');
            
            // ЭТАП 2: ЗАГРУЗКА JSON
            mtrace('--- ЭТАП 2: Загрузка JSON ---');
            $schedule_data = $this->load_schedule_json();
            if (empty($schedule_data)) {
                mtrace('КРИТИЧЕСКАЯ ОШИБКА: Не удалось загрузить данные расписания');
                throw new \moodle_exception('json_load_failed', 'local_schedule_sync');
            }
            
            mtrace('JSON загружен и декодирован успешно');
            mtrace('Записей в массиве: ' . count($schedule_data));
            mtrace('Память после загрузки JSON: ' . $this->format_bytes(memory_get_usage()));
            mtrace('');
            
            // ЭТАП 3: АНАЛИЗ ДАННЫХ
            mtrace('--- ЭТАП 3: Анализ структуры данных ---');
            $this->analyze_json_structure($schedule_data);
            mtrace('');
            
            // ЭТАП 4: ФИЛЬТРАЦИЯ ЗАПИСЕЙ
            mtrace('--- ЭТАП 4: Фильтрация записей ---');
            $exam_records = $this->filter_exam_records($schedule_data);
            mtrace('Найдено экзаменов/зачетов для заочных групп: ' . count($exam_records));
            mtrace('Память после фильтрации: ' . $this->format_bytes(memory_get_usage()));
            mtrace('');
            
            if (empty($exam_records)) {
                mtrace('Нет данных для обработки. Завершение задачи.');
                $this->log_completion_stats($starttime, $predbqueries);
                return true;
            }
            
            // ЭТАП 5: ГРУППИРОВКА ПО ГРУППАМ И ДИСЦИПЛИНАМ
            mtrace('--- ЭТАП 5: Группировка данных ---');
            $grouped_data = $this->group_exam_records($exam_records);
            mtrace('Уникальных комбинаций группа+дисциплина: ' . count($grouped_data));
            mtrace('');
            
            // ЭТАП 6: ОБРАБОТКА ЗАПИСЕЙ - ИСПРАВЛЕННАЯ ВЕРСИЯ
            mtrace('--- ЭТАП 6: Обработка записей ---');
            $processed = 0;
            $errors = 0;
            $updated_quizzes = [];
            $total_groups = count($grouped_data);
            
            foreach ($grouped_data as $key => $exam_group) {
                $current = $processed + $errors + 1;
                
                // Получаем информацию о группе из первой записи
                $main_record = is_array($exam_group) ? $exam_group[0] : $exam_group;
                
                mtrace("[$current/$total_groups] Обрабатываем: {$main_record['Группа']} - {$main_record['Дисциплина']}");
                
                // Если это массив записей (новая версия), обрабатываем как группу
                if (is_array($exam_group) && isset($exam_group[0])) {
                    mtrace("  Найдено экзаменов в группе: " . count($exam_group));
                    
                    try {
                        $result = $this->process_exam_group($exam_group);
                        if ($result['processed'] > 0) {
                            $processed += $result['processed'];
                            $updated_quizzes = array_merge($updated_quizzes, $result['updated_quizzes']);
                            mtrace("  РЕЗУЛЬТАТ: УСПЕШНО обработано {$result['processed']} тест(ов)");
                        } else {
                            mtrace("  РЕЗУЛЬТАТ: Пропущено (точное соответствие не найдено)");
                        }
                    } catch (\Exception $e) {
                        $errors++;
                        mtrace("  РЕЗУЛЬТАТ: ОШИБКА - " . $e->getMessage());
                        mtrace("  Трассировка:");
                        mtrace_exception($e);
                    }
                } else {
                    // Совместимость со старой версией (одна запись)
                    try {
                        $result = $this->process_exam_record($main_record);
                        if ($result['processed'] > 0) {
                            $processed += $result['processed'];
                            $updated_quizzes = array_merge($updated_quizzes, $result['updated_quizzes']);
                            mtrace("  РЕЗУЛЬТАТ: УСПЕШНО обработано {$result['processed']} тест(ов)");
                        } else {
                            mtrace("  РЕЗУЛЬТАТ: Пропущено (точное соответствие не найдено)");
                        }
                    } catch (\Exception $e) {
                        $errors++;
                        mtrace("  РЕЗУЛЬТАТ: ОШИБКА - " . $e->getMessage());
                        mtrace("  Трассировка:");
                        mtrace_exception($e);
                    }
                }
                
                // Промежуточная статистика каждые 10 записей
                if ($current % 10 == 0) {
                    $interim_time = microtime(true) - $starttime;
                    $interim_memory = memory_get_usage();
                    mtrace("  ПРОМЕЖУТОЧНАЯ СТАТИСТИКА:");
                    mtrace("     Обработано: $processed, Ошибок: $errors");
                    mtrace("     Время: " . round($interim_time, 2) . "с");
                    mtrace("     Память: " . $this->format_bytes($interim_memory));
                    mtrace("     Пиковая память: " . $this->format_bytes(memory_get_peak_usage()));
                }
                mtrace('');
            }
            
            // ЭТАП 7: ОЧИСТКА КЕШЕЙ
            mtrace('--- ЭТАП 7: Очистка кешей ---');
            if ($processed > 5) {
                mtrace('Очистка статических кешей после ' . $processed . ' обновлений');
                \core\task\manager::clear_static_caches();
                mtrace('Кеши очищены');
            }
            mtrace('');
            
            // ЭТАП 8: ФИНАЛЬНАЯ СТАТИСТИКА
            mtrace('--- ЭТАП 8: Финальная статистика ---');
            $this->log_final_results($processed, $errors, $updated_quizzes, $starttime, $predbqueries);
            
            return true;
            
        } catch (\Exception $e) {
            // КРИТИЧЕСКАЯ ОШИБКА
            $execution_time = microtime(true) - $starttime;
            $db_queries = $DB->perf_get_queries() - $predbqueries;
            
            mtrace('===============================================================================');
            mtrace('                         КРИТИЧЕСКАЯ ОШИБКА СИНХРОНИЗАЦИИ');
            mtrace('===============================================================================');
            mtrace('Время до ошибки: ' . round($execution_time, 2) . ' секунд');
            mtrace('DB запросов до ошибки: ' . $db_queries);
            mtrace('Память в момент ошибки: ' . $this->format_bytes(memory_get_usage()));
            mtrace('Пиковая память: ' . $this->format_bytes(memory_get_peak_usage()));
            mtrace('Ошибка: ' . $e->getMessage());
            mtrace('Файл: ' . $e->getFile() . ':' . $e->getLine());
            mtrace('');
            
            // Подробная информация об ошибке
            mtrace_exception($e);
            
            // Перебрасываем исключение для системы задач
            throw $e;
        }
    }
    
    /**
     * Группировать экзамены по семестрам и учебным годам
     * @param array $exam_records массив записей экзаменов (каждая содержит 'ДатаНачала')
     * @return array Массив сгруппированных экзаменов по году и сессии
     */
    private function group_exams_by_academic_year_and_session($exam_records) {
        if (empty($exam_records)) {
            return [];
        }
        
        $grouped_exams = [];
        
        foreach ($exam_records as $record) {
            $timestamp = $this->parse_exam_datetime($record['ДатаНачала']);
            if (!$timestamp) continue;
            
            // ОБНОВЛЕНО: Передаем запись экзамена для анализа ПериодКонтроля
            $academic_info = $this->determine_academic_year_and_session($timestamp, $record);
            $academic_year = $academic_info['academic_year'];
            $session = $academic_info['session'];
            
            // Формируем ключ для группировки (учебный_год + сессия)
            $group_key = $academic_year . '_' . $session;
            
            if (!isset($grouped_exams[$group_key])) {
                $grouped_exams[$group_key] = [];
            }
            
            // Добавляем запись в соответствующую группу
            $grouped_exams[$group_key][] = [
                'timestamp' => $timestamp,
                'record' => $record
            ];
        }
        
        // Сортируем экзамены внутри каждой группы по дате
        foreach ($grouped_exams as &$group) {
            usort($group, function($a, $b) {
                return $a['timestamp'] - $b['timestamp'];
            });
        }
        
        return $grouped_exams;
    }
    
    /**
     * Настройка лимитов времени и памяти
     */
    private function setup_limits() {
        mtrace('Настройка лимитов выполнения...');
        
        // Проверяем текущие лимиты
        mtrace('Текущие лимиты:');
        mtrace('  memory_limit: ' . ini_get('memory_limit'));
        mtrace('  max_execution_time: ' . ini_get('max_execution_time'));
        mtrace('  max_input_time: ' . ini_get('max_input_time'));
        mtrace('  post_max_size: ' . ini_get('post_max_size'));
        mtrace('  upload_max_filesize: ' . ini_get('upload_max_filesize'));
        
        // Увеличиваем лимит времени до 1 часа
        if (function_exists('core_php_time_limit::raise')) {
            \core_php_time_limit::raise(3600);
            mtrace('Лимит времени увеличен через core_php_time_limit::raise() до 3600 сек');
        } else {
            set_time_limit(3600);
            mtrace('Лимит времени увеличен через set_time_limit() до 3600 сек');
        }
        
        // Увеличиваем лимит памяти до 2GB
        $current_memory = ini_get('memory_limit');
        mtrace("Текущий лимит памяти: $current_memory");
        
        if (raise_memory_limit('2G')) {
            mtrace('Лимит памяти увеличен до 2G через raise_memory_limit()');
        } else {
            ini_set('memory_limit', '2G');
            mtrace('Лимит памяти установлен через ini_set()');
        }
        
        // Устанавливаем дополнительные лимиты
        ini_set('max_input_time', 3600);
        mtrace('max_input_time установлен в 3600 сек');
        
        // Проверяем итоговые лимиты
        mtrace('НОВЫЕ лимиты:');
        mtrace('  memory_limit: ' . ini_get('memory_limit'));
        mtrace('  max_execution_time: ' . ini_get('max_execution_time'));
        mtrace('  max_input_time: ' . ini_get('max_input_time'));
        
        // Дополнительная информация о системе
        if (function_exists('sys_getloadavg')) {
            $load = sys_getloadavg();
            mtrace('Загрузка системы: ' . implode(', ', $load));
        }
        
        mtrace('Доступная память системы: ' . $this->format_bytes(memory_get_usage(true)));
        mtrace('Используемая память: ' . $this->format_bytes(memory_get_usage()));
        mtrace('Пиковая память: ' . $this->format_bytes(memory_get_peak_usage()));
    }
    
    /**
     * Загрузить JSON файл с расписанием с максимальной отладкой
     * @return array|false
     */
    private function load_schedule_json() {
        // ТЕСТОВЫЕ ДАННЫЕ ДЛЯ ОТЛАДКИ
        // Раскомментируйте одну из строк ниже для тестирования:
        
        // ВАРИАНТ 1: Экзамен 28 июля 2025 в 15:00
         //return $this->get_test_data_variant_1();
        
        // ВАРИАНТ 2: Экзамен 28 июля 2025 в 10:00  
        // return $this->get_test_data_variant_2();
        
        // ВАРИАНТ 3: Экзамен 31 июля 2025 в 15:00
        //return $this->get_test_data_variant_3();
        
        // РАБОЧИЙ ВАРИАНТ: Загрузка реального JSON файла
         return $this->load_real_schedule_json();
    }
    
    /**
     * Загрузить реальный JSON файл с сервера
     */
    private function load_real_schedule_json() {
        $url = 'https://www.psuti.ru/sites/store/opendata/schedule/schedule.json';
        
        mtrace('Загрузка JSON с расписанием из: ' . $url);
        mtrace('Начало загрузки: ' . date('H:i:s'));
        $download_start = microtime(true);
        
        // Используем cURL для надежной загрузки большого файла
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 600); // 10 минут таймаут
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Moodle Schedule Sync Bot 1.0');
        curl_setopt($ch, CURLOPT_ENCODING, ''); // Поддержка сжатия
        
        mtrace('cURL настроен, начинаем загрузку...');
        
        $json_data = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_error = curl_error($ch);
        $download_info = curl_getinfo($ch);
        curl_close($ch);
        
        $download_time = microtime(true) - $download_start;
        mtrace('Загрузка завершена: ' . round($download_time, 2) . ' секунд');
        
        if ($http_code !== 200 || $json_data === false) {
            mtrace("ОШИБКА загрузки JSON:");
            mtrace("  HTTP код: $http_code");
            mtrace("  cURL ошибка: " . ($curl_error ?: 'нет'));
            mtrace("  Размер ответа: " . strlen($json_data ?: ''));
            return false;
        }
        
        $file_size = strlen($json_data);
        mtrace('JSON загружен успешно:');
        mtrace('  Размер: ' . $this->format_bytes($file_size));
        mtrace('  HTTP код: ' . $http_code);
        mtrace('  Content-Type: ' . ($download_info['content_type'] ?: 'неизвестно'));
        mtrace('  Скорость загрузки: ' . $this->format_bytes($download_info['speed_download']) . '/с');
        
        // ПАРСИНГ JSON С МАКСИМАЛЬНОЙ ОТЛАДКОЙ И ЗАЩИТОЙ ОТ ПАДЕНИЙ
        mtrace('Начинаем парсинг JSON...');
        mtrace('Память перед парсингом: ' . $this->format_bytes(memory_get_usage()));
        mtrace('Реальная память: ' . $this->format_bytes(memory_get_usage(true)));
        mtrace('Пиковая память: ' . $this->format_bytes(memory_get_peak_usage()));
        
        $parse_start = microtime(true);
        
        // Попробуем сначала проверить валидность первых символов
        $first_chars = substr($json_data, 0, 100);
        mtrace('Первые 100 символов JSON: ' . $first_chars);
        
        // Проверим последние символы  
        $last_chars = substr($json_data, -100);
        mtrace('Последние 100 символов JSON: ' . $last_chars);
        
        mtrace('Запускаем json_decode()... это может занять несколько минут для ' . $this->format_bytes($file_size));
        mtrace('Время начала парсинга: ' . date('H:i:s'));
        
        // Устанавливаем обработчик для отслеживания прогресса
        $memory_before = memory_get_usage();
        $real_memory_before = memory_get_usage(true);
        
        // Дополнительные проверки перед парсингом
        mtrace('ПРОВЕРКИ ПЕРЕД ПАРСИНГОМ:');
        mtrace('  Доступно памяти в системе: ' . $this->format_bytes($this->get_available_memory()));
        mtrace('  Размер JSON строки: ' . $this->format_bytes($file_size));
        mtrace('  Соотношение: ' . round($file_size / $this->get_available_memory() * 100, 2) . '%');
        
        // Устанавливаем обработчик ошибок
        set_error_handler(function($severity, $message, $file, $line) {
            mtrace("PHP ОШИБКА во время парсинга: $message в $file:$line");
            return false; // Пусть обработка продолжается
        });
        
        // Устанавливаем обработчик исключений
        set_exception_handler(function($exception) {
            mtrace("PHP ИСКЛЮЧЕНИЕ во время парсинга: " . $exception->getMessage());
            mtrace("Файл: " . $exception->getFile() . ":" . $exception->getLine());
        });
        
        mtrace('Запускаем json_decode с отслеживанием памяти каждые 5 секунд...');
        
        // Создаем процесс-наблюдатель памяти в фоне (если возможно)
        $memory_monitor_start = microtime(true);
        
        try {
            // Пробуем декодировать с максимальной глубиной
            $decoded = json_decode($json_data, true, 512, JSON_BIGINT_AS_STRING);
            
            $parse_time = microtime(true) - $parse_start;
            $memory_after = memory_get_usage();
            $real_memory_after = memory_get_usage(true);
            $memory_used = $memory_after - $memory_before;
            $real_memory_used = $real_memory_after - $real_memory_before;
            
            mtrace('json_decode() завершен УСПЕШНО!');
            mtrace('Время парсинга: ' . round($parse_time, 2) . ' секунд');
            mtrace('Память до парсинга: ' . $this->format_bytes($memory_before));
            mtrace('Память после парсинга: ' . $this->format_bytes($memory_after));
            mtrace('Реальная память до: ' . $this->format_bytes($real_memory_before));
            mtrace('Реальная память после: ' . $this->format_bytes($real_memory_after));
            mtrace('Использовано памяти: ' . $this->format_bytes($memory_used));
            mtrace('Реально использовано памяти: ' . $this->format_bytes($real_memory_used));
            mtrace('Пиковая память: ' . $this->format_bytes(memory_get_peak_usage()));
            
        } catch (\Exception $e) {
            mtrace('КРИТИЧЕСКАЯ ОШИБКА при парсинге JSON:');
            mtrace('  Исключение: ' . $e->getMessage());
            mtrace('  Файл: ' . $e->getFile() . ':' . $e->getLine());
            mtrace('  Память в момент ошибки: ' . $this->format_bytes(memory_get_usage()));
            return false;
        } catch (\Error $e) {
            mtrace('КРИТИЧЕСКАЯ ОШИБКА PHP при парсинге JSON:');
            mtrace('  Ошибка: ' . $e->getMessage());
            mtrace('  Файл: ' . $e->getFile() . ':' . $e->getLine());
            mtrace('  Память в момент ошибки: ' . $this->format_bytes(memory_get_usage()));
            return false;
        } finally {
            // Восстанавливаем обработчики
            restore_error_handler();
            restore_exception_handler();
        }
        
        // Проверяем результат декодирования
        if ($decoded === null) {
            mtrace('ОШИБКА: json_decode вернул NULL');
            mtrace('JSON Error Code: ' . json_last_error());
            mtrace('JSON Error Message: ' . json_last_error_msg());
            
            // Дополнительная диагностика
            if (json_last_error() === JSON_ERROR_DEPTH) {
                mtrace('Попробуем с меньшей глубиной...');
                $decoded = json_decode($json_data, true, 128);
                if ($decoded === null) {
                    mtrace('Не помогло, JSON слишком сложный');
                    return false;
                } else {
                    mtrace('Успешно с глубиной 128');
                }
            } else {
                return false;
            }
        }
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            mtrace('ОШИБКА парсинга JSON:');
            mtrace('  Код ошибки: ' . json_last_error());
            mtrace('  Сообщение: ' . json_last_error_msg());
            
            // Попробуем найти проблемное место в JSON
            if (function_exists('json_last_error_msg')) {
                mtrace('  Подробности: ' . json_last_error_msg());
            }
            
            return false;
        }
        
        // Проверим, что получили массив
        if (!is_array($decoded)) {
            mtrace('ОШИБКА: JSON декодирован не как массив, а как: ' . gettype($decoded));
            return false;
        }
        
        mtrace('JSON успешно декодирован в массив PHP');
        mtrace('Количество элементов в массиве: ' . count($decoded));
        
        // Освобождаем память от сырых данных JSON НЕМЕДЛЕННО
        mtrace('Освобождаем память от сырых JSON данных...');
        $memory_before_cleanup = memory_get_usage();
        $real_memory_before_cleanup = memory_get_usage(true);
        
        unset($json_data);
        
        // ПРИНУДИТЕЛЬНО вызываем сборщик мусора НЕСКОЛЬКО РАЗ
        if (function_exists('gc_collect_cycles')) {
            mtrace('Запускаем сборщик мусора...');
            for ($i = 0; $i < 3; $i++) {
                $collected = gc_collect_cycles();
                mtrace("  Цикл $i: освобождено $collected объектов");
                if ($collected == 0) break; // Больше нечего собирать
            }
        }
        
        $memory_after_cleanup = memory_get_usage();
        $real_memory_after_cleanup = memory_get_usage(true);
        $memory_freed = $memory_before_cleanup - $memory_after_cleanup;
        $real_memory_freed = $real_memory_before_cleanup - $real_memory_after_cleanup;
        
        mtrace('РЕЗУЛЬТАТ ОЧИСТКИ ПАМЯТИ:');
        mtrace('  Память до очистки: ' . $this->format_bytes($memory_before_cleanup));
        mtrace('  Память после очистки: ' . $this->format_bytes($memory_after_cleanup));
        mtrace('  Реальная память до: ' . $this->format_bytes($real_memory_before_cleanup));
        mtrace('  Реальная память после: ' . $this->format_bytes($real_memory_after_cleanup));
        mtrace('  Освобождено памяти: ' . $this->format_bytes($memory_freed));
        mtrace('  Реально освобождено: ' . $this->format_bytes($real_memory_freed));
        mtrace('  Текущая пиковая память: ' . $this->format_bytes(memory_get_peak_usage()));
        
        return $decoded;
    }
    
    /**
     * ТЕСТОВЫЕ ДАННЫЕ - ВАРИАНТ 1: Экзамен 28 июля 2025 в 15:00
     */
    private function get_test_data_variant_1() {
        mtrace('ИСПОЛЬЗУЮТСЯ ТЕСТОВЫЕ ДАННЫЕ - ВАРИАНТ 1: Два экзамена сегодня с интервалом в 4 часа');

        $today = date('d.m.Y'); // Текущая дата в формате "dd.mm.yyyy"

        return [
            [
                "РасписаниеИД" => "test-variant-1-1",
                "ТипРасписания" => "Фактическое расписание",
                "ДатаНачала" => "$today 10:00:00",
                "ДатаОкончания" => "$today 11:35:00",
                "Подразделение" => "информационных систем и технологий (Факультет №2)",
                "УровеньПодготовки" => "Бакалавриат",
                "ФормаОбучения" => "Заочная",
                "НаправлениеПодготовки" => "Информатика и вычислительная техника",
                "Курс" => "Первый",
                "Группа" => "ИВТз-41",
                "Подгруппа" => "",
                "Преподаватель" => "Тестовый Преподаватель Александрович",
                "ПреподавательКод" => "000001083",
                "ПреподавательФизЛицоКод" => "6109в0063",
                "Кафедра" => "Иностранных языков",
                "Дисциплина" => "Иностранный язык",
                "Нагрузка" => "Экзамен",
                "Аудитория" => "2-02-10",
                "УчебныйГод" => "2024 - 2025",
                "ПериодКонтроля" => "Летняя сессия - 1 курс"
            ],
            [
                "РасписаниеИД" => "test-variant-1-2",
                "ТипРасписания" => "Фактическое расписание",
                "ДатаНачала" => "$today 14:00:00",
                "ДатаОкончания" => "$today 15:35:00",
                "Подразделение" => "информационных систем и технологий (Факультет №2)",
                "УровеньПодготовки" => "Бакалавриат",
                "ФормаОбучения" => "Заочная",
                "НаправлениеПодготовки" => "Информатика и вычислительная техника",
                "Курс" => "Первый",
                "Группа" => "ИВТз-41",
                "Подгруппа" => "",
                "Преподаватель" => "Тестовый Преподаватель Александрович",
                "ПреподавательКод" => "000001083",
                "ПреподавательФизЛицоКод" => "6109в0063",
                "Кафедра" => "Иностранных языков",
                "Дисциплина" => "Иностранный язык",
                "Нагрузка" => "Экзамен",
                "Аудитория" => "2-02-10",
                "УчебныйГод" => "2024 - 2025",
                "ПериодКонтроля" => "Летняя сессия - 1 курс"
            ]
        ];
    }
    
    /**
     * ТЕСТОВЫЕ ДАННЫЕ - ВАРИАНТ 2: Экзамен 28 июля 2025 в 10:00
     */
    private function get_test_data_variant_2() {
        mtrace('ИСПОЛЬЗУЮТСЯ ТЕСТОВЫЕ ДАННЫЕ - ВАРИАНТ 2: Экзамен 28 июля 2025 в 10:00');
        
        return [
            [
                "РасписаниеИД" => "test-variant-2", 
                "ТипРасписания" => "Фактическое расписание",
                "ДатаНачала" => "28.07.2025 10:00:00",
                "ДатаОкончания" => "28.07.2025 11:35:00",
                "Подразделение" => "информационных систем и технологий (Факультет №2)",
                "УровеньПодготовки" => "Бакалавриат",
                "ФормаОбучения" => "Заочная",
                "НаправлениеПодготовки" => "Информатика и вычислительная техника",
                "Курс" => "Первый",
                "Группа" => "ИВТз-42",
                "Подгруппа" => "",
                "Преподаватель" => "Тестовый Преподаватель Иванович",
                "ПреподавательКод" => "000001084",
                "ПреподавательФизЛицоКод" => "6109в0064",
                "Кафедра" => "Иностранных языков",
                "Дисциплина" => "Иностранный язык",
                "Нагрузка" => "Зачет",
                "Аудитория" => "2-02-11",
                "УчебныйГод" => "2024 - 2025",
                "ПериодКонтроля" => "Летняя сессия - 1 курс"
            ]
        ];
    }
    
    /**
     * ТЕСТОВЫЕ ДАННЫЕ - ВАРИАНТ 3: Экзамен 31 июля 2025 в 15:00
     */
    private function get_test_data_variant_3() {
        mtrace('ИСПОЛЬЗУЮТСЯ ТЕСТОВЫЕ ДАННЫЕ - ВАРИАНТ 3: Экзамен 31 июля 2025 в 15:00');
        
        return [
            [
                "РасписаниеИД" => "test-variant-3",
                "ТипРасписания" => "Фактическое расписание", 
                "ДатаНачала" => "31.07.2025 15:00:00",
                "ДатаОкончания" => "31.07.2025 16:35:00",
                "Подразделение" => "информационных систем и технологий (Факультет №2)",
                "УровеньПодготовки" => "Бакалавриат",
                "ФормаОбучения" => "Заочная",
                "НаправлениеПодготовки" => "Информатика и вычислительная техника",
                "Курс" => "Первый",
                "Группа" => "ИВТз-41",
                "Подгруппа" => "",
                "Преподаватель" => "Тестовый Преподаватель Петрович",
                "ПреподавательКод" => "000001085",
                "ПреподавательФизЛицоКод" => "6109в0065",
                "Кафедра" => "Иностранных языков", 
                "Дисциплина" => "Иностранный язык",
                "Нагрузка" => "Экзамен",
                "Аудитория" => "2-02-12",
                "УчебныйГод" => "2024 - 2025",
                "ПериодКонтроля" => "Летняя сессия - 1 курс"
            ]
        ];
    }
    
    /**
     * Анализ структуры JSON данных
     */
    private function analyze_json_structure($data) {
        mtrace('Анализируем структуру данных...');
        
        if (!is_array($data)) {
            mtrace('ОШИБКА: Данные не являются массивом');
            return;
        }
        
        $total_records = count($data);
        mtrace("Всего записей в JSON: $total_records");
        
        if ($total_records === 0) {
            mtrace('ВНИМАНИЕ: Массив пуст');
            return;
        }
        
        // Анализируем первую запись
        $first_record = reset($data);
        if (is_array($first_record)) {
            mtrace('Поля в записях: ' . implode(', ', array_keys($first_record)));
            
            // Проверяем наличие ключевых полей
            $required_fields = ['Группа', 'Дисциплина', 'Нагрузка', 'ДатаНачала'];
            foreach ($required_fields as $field) {
                if (isset($first_record[$field])) {
                    mtrace("  СТАТУС: Поле '$field' присутствует");
                } else {
                    mtrace("  КРИТИЧНО: Поле '$field' отсутствует!");
                }
            }
        }
        
        // Примеры данных (первые 3 записи)
        mtrace('Примеры записей:');
        for ($i = 0; $i < min(3, $total_records); $i++) {
            $record = $data[$i];
            mtrace("  Запись $i: Группа='{$record['Группа']}', Дисциплина='{$record['Дисциплина']}', Нагрузка='{$record['Нагрузка']}'");
        }
    }
    
    /**
     * Фильтровать записи - только заочные группы и экзамены/зачеты
     * @param array $schedule_data
     * @return array
     */
    private function filter_exam_records($schedule_data) { 
        mtrace('Начинаем фильтрацию записей...');
        $filter_start = microtime(true);
        
        $filtered = [];
        $total_records = count($schedule_data);
        $z_groups_found = 0;
        $d_groups_excluded = 0; // Счетчик исключенных групп с "д"
        $oz_groups_excluded = 0; // Счетчик исключенных групп с "оз"
        $setup_sessions_excluded = 0; // НОВОЕ: Счетчик исключенных установочных сессий
        $exam_records_found = 0;
        $unique_groups = [];
        $unique_loads = [];
        $unique_periods = []; // НОВОЕ: Для анализа периодов контроля
        
        mtrace("Обрабатываем $total_records записей...");
        
        foreach ($schedule_data as $index => $record) {
            // Прогресс каждые 5000 записей
            if ($index % 5000 == 0 && $index > 0) {
                mtrace("  Обработано $index/$total_records записей...");
            }
            
            // Проверяем название группы
            $group_name = $record['Группа'] ?? '';
            $unique_groups[$group_name] = true;
            
            // НОВОЕ: Проверяем период контроля
            $period_control = $record['ПериодКонтроля'] ?? '';
            $unique_periods[$period_control] = true;
            
            // НОВОЕ: ИСКЛЮЧАЕМ записи с установочной сессией
            if (stripos($period_control, 'установочная сессия') !== false) {
                $setup_sessions_excluded++;
                continue;
            }
            
            // ИСКЛЮЧАЕМ группы с маленькой "д" (дистанционные, например, РСОд-31)
            if (strpos($group_name, 'д') !== false) {
                $d_groups_excluded++;
                continue;
            }

            // ИСКЛЮЧАЕМ группы с "оз" (очно-заочные, например, РСОоз-31)
            if (strpos($group_name, 'оз') !== false) {
                $oz_groups_excluded++;
                continue;
            }
            
            // Оставляем только группы с маленькой "з" (заочные, например, РСОз-31)
            if (strpos($group_name, 'з') === false) {
                continue;
            }
            
            $z_groups_found++;
            
            // Проверяем, что это экзамен или зачет
            $load_type = mb_strtolower($record['Нагрузка'] ?? '');
            $unique_loads[$record['Нагрузка'] ?? ''] = true;
            
            if (strpos($load_type, 'экзамен') !== false || strpos($load_type, 'зачет') !== false) {
                $filtered[] = $record;
                $exam_records_found++;
            }
        }
        
        $filter_time = microtime(true) - $filter_start;
        
        mtrace('Фильтрация завершена за: ' . round($filter_time, 2) . ' секунд');
        mtrace("СТАТИСТИКА ФИЛЬТРАЦИИ:");
        mtrace("  Всего записей в JSON: $total_records");
        mtrace("  Уникальных групп: " . count($unique_groups));
        mtrace("  Записей с заочными группами (содержат 'з'): $z_groups_found");
        mtrace("  Исключено групп с буквой 'д': $d_groups_excluded");
        mtrace("  Исключено групп с 'оз': $oz_groups_excluded");
        mtrace("  ИСКЛЮЧЕНО УСТАНОВОЧНЫХ СЕССИЙ: $setup_sessions_excluded"); // НОВОЕ
        mtrace("  Экзаменов/зачетов в заочных группах: $exam_records_found");
        mtrace("  Память после фильтрации: " . $this->format_bytes(memory_get_usage()));
        
        // Показываем уникальные типы нагрузки
        mtrace("Найденные типы нагрузки:");
        $load_types = array_keys($unique_loads);
        sort($load_types);
        foreach (array_slice($load_types, 0, 10) as $load) {
            mtrace("  - '$load'");
        }
        if (count($load_types) > 10) {
            mtrace("  ... и еще " . (count($load_types) - 10) . " типов");
        }
        
        // НОВОЕ: Показываем уникальные периоды контроля для анализа
        mtrace("Найденные периоды контроля:");
        $periods = array_keys($unique_periods);
        sort($periods);
        foreach (array_slice($periods, 0, 15) as $period) {
            if (stripos($period, 'установочная') !== false) {
                mtrace("  - '$period' (ИСКЛЮЧЕНО)");
            } else {
                mtrace("  - '$period'");
            }
        }
        if (count($periods) > 15) {
            mtrace("  ... и еще " . (count($periods) - 15) . " периодов");
        }
        
        return $filtered;
    }
    
    /**
     * Группировка записей по группе и дисциплине - ИСПРАВЛЕННАЯ ВЕРСИЯ
     * Теперь собирает ВСЕ записи экзаменов по одной дисциплине для правильной обработки пересдач
     */
    private function group_exam_records($records) {
        mtrace('Группируем записи по группам и дисциплинам...');
        
        $grouped = [];
        $seen_records = []; // Для отслеживания дублей
        $duplicate_count = 0;
        
        foreach ($records as $index => $record) {
            // Создаем уникальный ключ для записи
            $record_key = $record['Группа'] . '|' . $record['Дисциплина'] . '|' . $record['ДатаНачала'] . '|' . $record['ПериодКонтроля'];
            
            // Проверяем на дубли
            if (isset($seen_records[$record_key])) {
                $duplicate_count++;
                mtrace("  ДУБЛЬ #$duplicate_count: Группа={$record['Группа']}, Дисциплина={$record['Дисциплина']}, Дата={$record['ДатаНачала']}, Период={$record['ПериодКонтроля']}");
                continue; // Пропускаем дубль
            }
            $seen_records[$record_key] = true;
            
            $key = $record['Группа'] . '|' . $record['Дисциплина'];
            
            // Сохраняем ВСЕ записи для каждой комбинации, а не только первую
            if (!isset($grouped[$key])) {
                $grouped[$key] = [];
            }
            $grouped[$key][] = $record;
        }
        
        // Сортируем экзамены по дате для каждой группы И проверяем корректность
        foreach ($grouped as $key => &$group_records) {
            usort($group_records, function($a, $b) {
                $timestamp_a = $this->parse_exam_datetime($a['ДатаНачала']);
                $timestamp_b = $this->parse_exam_datetime($b['ДатаНачала']);
                return $timestamp_a - $timestamp_b;
            });
            
            mtrace("  Группа $key: найдено " . count($group_records) . " экзамен(ов)");
            
            // УЛУЧШЕННЫЙ ВЫВОД с анализом сессий
            $sessions_found = [];
            foreach ($group_records as $i => $rec) {
                $timestamp = $this->parse_exam_datetime($rec['ДатаНачала']);
                if ($timestamp) {
                    $academic_info = $this->determine_academic_year_and_session($timestamp, $rec);
                    $session_key = $academic_info['academic_year'] . ' ' . $academic_info['session'];
                    $sessions_found[$session_key] = true;
                    
                    mtrace("    Экзамен " . ($i + 1) . ": " . $rec['ДатаНачала'] . " (" . $rec['Нагрузка'] . ") -> $session_key сессия");
                } else {
                    mtrace("    Экзамен " . ($i + 1) . ": " . $rec['ДатаНачала'] . " (" . $rec['Нагрузка'] . ") -> ОШИБКА ПАРСИНГА ДАТЫ");
                }
            }
            
            if (count($sessions_found) > 1) {
                mtrace("  ВНИМАНИЕ: В группе $key найдены экзамены из разных сессий: " . implode(', ', array_keys($sessions_found)));
            }
        }
        
        mtrace('Группировка завершена:');
        mtrace("  Исходных записей: " . count($records));
        mtrace("  Обнаружено и пропущено дублей: $duplicate_count");
        mtrace("  Уникальных записей: " . array_sum(array_map('count', $grouped)));
        mtrace("  Уникальных комбинаций группа+дисциплина: " . count($grouped));
        
        return $grouped;
    }

    /**
     * Улучшенная группировка тестов с заданиями - ПЕРЕРАБОТАННАЯ ВЕРСИЯ
     * @param int $course_id
     * @param array $quizzes Все итоговые тесты в курсе
     * @param array $all_assignments Все задания в курсе ['practice_ids' => array, 'control_ids' => array]
     * @return array Массив групп [quiz_id => ['practice_ids' => array, 'control_ids' => array]]
     */
    private function improved_group_quizzes_with_assignments($course_id, $quizzes, $all_assignments) {
        global $DB;
        
        mtrace("      УЛУЧШЕННАЯ ГРУППИРОВКА:");
        mtrace("        Тестов в курсе: " . count($quizzes));
        mtrace("        Практик в курсе: " . count($all_assignments['practice_ids']));
        mtrace("        Контрольных в курсе: " . count($all_assignments['control_ids']));
        
        // Если только один тест - применяем все задания к нему
        if (count($quizzes) <= 1) {
            mtrace("        ЛОГИКА: Один тест - применяем все задания");
            $quiz = reset($quizzes);
            return [
                $quiz->id => $all_assignments
            ];
        }
        
        // Для каждого теста создаем пустой массив заданий
        $result = [];
        foreach ($quizzes as $quiz) {
            $result[$quiz->id] = [
                'practice_ids' => [],
                'control_ids' => []
            ];
        }
        
        // Несколько тестов - анализируем по тематике
        mtrace("        ЛОГИКА: Несколько тестов - группируем по тематике");
        
        // Извлекаем тематику из каждого теста
        $quiz_topics = [];
        foreach ($quizzes as $quiz) {
            $topic = $this->extract_topic_from_name($quiz->name);
            $quiz_topics[$quiz->id] = $topic;
            mtrace("          ТЕСТ '$quiz->name' -> тематика: " . ($topic ?: 'не определена'));
        }
        
        // Сопоставляем задания с тестами по тематике
        foreach ($all_assignments['practice_ids'] as $cm_id) {
            $activity_name = $this->get_activity_name($cm_id);
            $activity_topic = $this->extract_topic_from_name($activity_name);
            
            mtrace("          ПРАКТИКА '$activity_name' -> тематика: " . ($activity_topic ?: 'не определена'));
            
            // Пытаемся найти тест с той же тематикой
            $matched_quiz_id = null;
            foreach ($quiz_topics as $quiz_id => $quiz_topic) {
                if ($quiz_topic && $activity_topic && 
                    $this->topics_match($quiz_topic, $activity_topic)) {
                    $matched_quiz_id = $quiz_id;
                    break;
                }
            }
            
            // Если найден подходящий тест, добавляем к нему практику
            if ($matched_quiz_id) {
                $result[$matched_quiz_id]['practice_ids'][] = $cm_id;
                $quiz_name = '';
                foreach ($quizzes as $q) {
                    if ($q->id == $matched_quiz_id) {
                        $quiz_name = $q->name;
                        break;
                    }
                }
                mtrace("            СОПОСТАВЛЕНИЕ: Практика '$activity_name' -> тест '$quiz_name'");
            } else {
                // Если не нашли соответствия, пробуем назначить по частичному совпадению названий
                $best_match = $this->find_best_name_match($activity_name, $quizzes);
                if ($best_match) {
                    $result[$best_match->id]['practice_ids'][] = $cm_id;
                    mtrace("            СОПОСТАВЛЕНИЕ (по частичному совпадению): Практика '$activity_name' -> тест '$best_match->name'");
                } else {
                    mtrace("            НЕ СОПОСТАВЛЕНО: Практика '$activity_name'");
                }
            }
        }
        
        // Аналогично для контрольных работ
        foreach ($all_assignments['control_ids'] as $cm_id) {
            $activity_name = $this->get_activity_name($cm_id);
            $activity_topic = $this->extract_topic_from_name($activity_name);
            
            mtrace("          КОНТРОЛЬНАЯ '$activity_name' -> тематика: " . ($activity_topic ?: 'не определена'));
            
            // Пытаемся найти тест с той же тематикой
            $matched_quiz_id = null;
            foreach ($quiz_topics as $quiz_id => $quiz_topic) {
                if ($quiz_topic && $activity_topic && 
                    $this->topics_match($quiz_topic, $activity_topic)) {
                    $matched_quiz_id = $quiz_id;
                    break;
                }
            }
            
            // Если найден подходящий тест, добавляем к нему контрольную
            if ($matched_quiz_id) {
                $result[$matched_quiz_id]['control_ids'][] = $cm_id;
                $quiz_name = '';
                foreach ($quizzes as $q) {
                    if ($q->id == $matched_quiz_id) {
                        $quiz_name = $q->name;
                        break;
                    }
                }
                mtrace("            СОПОСТАВЛЕНИЕ: Контрольная '$activity_name' -> тест '$quiz_name'");
            } else {
                // Если не нашли соответствия, пробуем назначить по частичному совпадению названий
                $best_match = $this->find_best_name_match($activity_name, $quizzes);
                if ($best_match) {
                    $result[$best_match->id]['control_ids'][] = $cm_id;
                    mtrace("            СОПОСТАВЛЕНИЕ (по частичному совпадению): Контрольная '$activity_name' -> тест '$best_match->name'");
                } else {
                    mtrace("            НЕ СОПОСТАВЛЕНО: Контрольная '$activity_name'");
                }
            }
        }
        
        // Выводим итоговое сопоставление
        foreach ($quizzes as $quiz) {
            mtrace("          ГРУППА '$quiz->name':");
            mtrace("            Практик: " . count($result[$quiz->id]['practice_ids']));
            mtrace("            Контрольных: " . count($result[$quiz->id]['control_ids']));
        }
        
        return $result;
    }

    /**
     * Извлечь тематику из названия активности
     * @param string $name Название активности
     * @return string|null Извлеченная тематика или null, если не найдена
     */
    private function extract_topic_from_name($name) {
        // Ищем текст в скобках - наиболее частый способ указания тематики
        if (preg_match('/$$([^)]+)$$/', $name, $matches)) {
            return trim($matches[1]);
        }
        
        // Если нет скобок, ищем после тире или двоеточия
        if (preg_match('/[-:]\s*(.+)$/', $name, $matches)) {
            return trim($matches[1]);
        }
        
        return null; // Не удалось извлечь тематику
    }
    
    /**
     * Проверка соответствия тематик
     * @param string $topic1
     * @param string $topic2
     * @return bool
     */
    private function topics_match($topic1, $topic2) {
        // Проверяем на точное совпадение (регистронезависимо)
        if (mb_strtolower($topic1) === mb_strtolower($topic2)) {
            return true;
        }
        
        // Проверяем на включение одной тематики в другую
        if (mb_stripos($topic1, $topic2) !== false || mb_stripos($topic2, $topic1) !== false) {
            return true;
        }
        
        return false;
    }

    /**
     * Найти наиболее подходящий тест по названию задания
     * @param string $activity_name
     * @param array $quizzes
     * @return object|null
     */
    private function find_best_name_match($activity_name, $quizzes) {
        $activity_name = mb_strtolower($activity_name);
        $best_match = null;
        $max_common_words = 0;
        
        foreach ($quizzes as $quiz) {
            $quiz_name = mb_strtolower($quiz->name);
            
            // Убираем "Итоговый тест" из названия теста для сравнения
            $quiz_name = str_replace('итоговый тест', '', $quiz_name);
            
            // Подсчитываем количество общих слов
            $activity_words = preg_split('/\s+/', $activity_name);
            $quiz_words = preg_split('/\s+/', $quiz_name);
            
            $common_words = 0;
            foreach ($activity_words as $word) {
                if (strlen($word) > 3 && in_array($word, $quiz_words)) {
                    $common_words++;
                }
            }
            
            if ($common_words > $max_common_words) {
                $max_common_words = $common_words;
                $best_match = $quiz;
            }
        }
        
        // Считаем совпадение значимым, если нашли хотя бы 2 общих слова
        return ($max_common_words >= 2) ? $best_match : null;
    }
    
    /**
     * Обработать группу экзаменов - ПОЛНОСТЬЮ ОБНОВЛЕННАЯ ВЕРСИЯ
     * @param array $exam_records массив записей экзаменов для одной группы и дисциплины
     * @return array ['processed' => int, 'updated_quizzes' => array]
     */
    /**
     * Обработать группу экзаменов - ИСПРАВЛЕННАЯ ВЕРСИЯ группировки
     * @param array $exam_records массив записей экзаменов для одной группы и дисциплины
     * @return array ['processed' => int, 'updated_quizzes' => array]
     */
    private function process_exam_group($exam_records) {
        global $DB;
        
        $step_start = microtime(true);
        $total_processed = 0;
        $updated_quizzes = [];
        
        // Берем первую запись для получения основной информации
        $main_record = $exam_records[0];
        
        mtrace("  НАЧАЛО ОБРАБОТКИ ГРУППЫ ЭКЗАМЕНОВ");
        mtrace("    Группа: {$main_record['Группа']}");
        mtrace("    Дисциплина: {$main_record['Дисциплина']}");
        mtrace("    Курс: {$main_record['Курс']}");
        mtrace("    Учебный год: {$main_record['УчебныйГод']}");
        mtrace("    Период контроля: {$main_record['ПериодКонтроля']}");
        mtrace("    Количество экзаменов: " . count($exam_records));
        
        // ИСПРАВЛЕНО: Создаем массив экзаменов с timestamp'ами И связанными записями
        $exam_data_with_timestamps = [];
        foreach ($exam_records as $i => $record) {
            $timestamp = $this->parse_exam_datetime($record['ДатаНачала']);
            if ($timestamp) {
                $exam_data_with_timestamps[] = [
                    'timestamp' => $timestamp,
                    'record' => $record,
                    'original_index' => $i,
                    'debug_info' => "exam_{$i}_" . date('Y-m-d_H-i', $timestamp)
                ];
                mtrace("    Экзамен " . ($i + 1) . ": " . date('d.m.Y H:i', $timestamp) . " ({$record['Нагрузка']}) - {$record['ПериодКонтроля']}");
            } else {
                mtrace("    ОШИБКА ПАРСИНГА: Экзамен " . ($i + 1) . ": {$record['ДатаНачала']} - не удалось распарсить");
            }
        }
        
        if (empty($exam_data_with_timestamps)) {
            mtrace("  СТАТУС: Ошибка парсинга дат экзаменов");
            return ['processed' => 0, 'updated_quizzes' => []];
        }
        
        // КРИТИЧЕСКОЕ ИСПРАВЛЕНИЕ: Группируем экзамены с защитой от перезаписи ссылок
        $grouped_exams_by_year = [];
        
        mtrace("    ГРУППИРОВКА ЭКЗАМЕНОВ (используем готовый УчебныйГод):");
        foreach ($exam_data_with_timestamps as $exam_data) {
            $timestamp = $exam_data['timestamp'];
            $record = $exam_data['record'];
            $debug_info = $exam_data['debug_info'];
            
            // Определяем учебный год, сессию и курс для этого экзамена
            $academic_info = $this->determine_academic_year_and_session($timestamp, $record);
            $key = $academic_info['academic_year'] . '_' . $academic_info['session'];
            
            mtrace("      [$debug_info] " . date('d.m.Y H:i', $timestamp) . " ({$record['ПериодКонтроля']}) -> $key");
            
            if (!isset($grouped_exams_by_year[$key])) {
                $grouped_exams_by_year[$key] = [];
            }
            
            // КРИТИЧЕСКИ ВАЖНО: создаем глубокую копию всех данных
            $grouped_exams_by_year[$key][] = [
                'timestamp' => $timestamp,
                'record' => $record, // Оригинальная запись
                'academic_info' => $academic_info,
                'debug_info' => $debug_info
            ];
        }
        
        // ИСПРАВЛЕНО: Сортируем экзамены БЕЗ ИСПОЛЬЗОВАНИЯ ССЫЛОК для избежания перезаписи
        $sorted_groups = [];
        foreach ($grouped_exams_by_year as $key => $group) {
            $sorted_group = $group; // копируем группу
            usort($sorted_group, function($a, $b) {
                return $a['timestamp'] - $b['timestamp'];
            });
            $sorted_groups[$key] = $sorted_group;
        }
        $grouped_exams_by_year = $sorted_groups;
        // НЕ используем unset() поскольку мы не использовали ссылки
        
        // ПРОВЕРКА: Выводим что получилось с детальной верификацией
        mtrace("    РЕЗУЛЬТАТ ГРУППИРОВКИ ПО УЧЕБНЫМ ГОДАМ И СЕССИЯМ:");
        foreach ($grouped_exams_by_year as $key => $group) {
            list($academic_year, $session) = explode('_', $key);
            mtrace("      $academic_year, $session сессия: " . count($group) . " экзамен(ов)");
            
            foreach ($group as $i => $exam_data) {
                $date_str = date('d.m.Y H:i', $exam_data['timestamp']);
                $period = $exam_data['record']['ПериодКонтроля'];
                $load = $exam_data['record']['Нагрузка'];
                $debug_info = $exam_data['debug_info'];
                
                // ПРОВЕРКА: соответствует ли дата экзамена сессии
                $exam_month = (int)date('n', $exam_data['timestamp']);
                $expected_session = '';
                if ($exam_month >= 1 && $exam_month <= 2) {
                    $expected_session = 'зимняя';
                } elseif ($exam_month >= 3 && $exam_month <= 8) {
                    $expected_session = 'летняя';
                } elseif ($exam_month >= 9 && $exam_month <= 12) {
                    $expected_session = 'зимняя';
                }
                
                $validation_status = '';
                if ($expected_session && $expected_session === $session) {
                    $validation_status = " ✓";
                } elseif ($expected_session && $expected_session !== $session) {
                    $validation_status = " ❌ [ДОЛЖНО БЫТЬ: {$expected_session} сессия]";
                }
                
                mtrace("        Экзамен " . ($i + 1) . ": $date_str ($load) - $period [$debug_info]$validation_status");
            }
        }
        
        // Обрабатываем каждую группу экзаменов (по учебному году и сессии)
        foreach ($grouped_exams_by_year as $key => $group_exam_data) {
            list($academic_year, $session) = explode('_', $key);
            
            mtrace("    ОБРАБОТКА ГРУППЫ ЭКЗАМЕНОВ: $academic_year, $session сессия");
            
            // Определяем курс для ЭТОЙ конкретной группы экзаменов
            $course_year = null;
            
            // Пытаемся получить курс из ПериодКонтроля первого экзамена в группе
            $first_exam_in_group = reset($group_exam_data);
            if (isset($first_exam_in_group['academic_info']['course_year']) && $first_exam_in_group['academic_info']['course_year']) {
                $course_year = $first_exam_in_group['academic_info']['course_year'];
                mtrace("    КУРС ОПРЕДЕЛЕН из ПериодКонтроля: $course_year курс");
            } else {
                // Fallback: используем курс из основной записи
                $course_year = $this->parse_course_year($main_record['Курс']);
                mtrace("    КУРС ОПРЕДЕЛЕН из основного поля Курс: $course_year курс");
            }
            
            if ($course_year === false || $course_year === null) {
                mtrace("    СТАТУС: Ошибка определения года обучения для группы $academic_year, $session");
                continue;
            }
            
            // Извлекаем timestamps из группы
            $group_timestamps = array_column($group_exam_data, 'timestamp');
            
            // Ищем точно соответствующий курс с ПРАВИЛЬНЫМ курсом
            mtrace("    ПОИСК СООТВЕТСТВУЮЩЕГО КУРСА");
            $course = $this->find_exact_course(
                $main_record['Группа'], 
                $main_record['Дисциплина'], 
                $course_year,
                $academic_year,
                $session
            );
            
            if (!$course) {
                mtrace("    СТАТУС: Соответствующий курс не найден для $academic_year, $session сессия, $course_year курс");
                continue; // Переходим к следующей группе экзаменов
            }
            
            // Получаем все группы Moodle в найденном курсе
            $moodle_groups = $this->get_moodle_groups_in_course($course->id);
            
            // Сопоставляем группу из расписания с группой Moodle
            $moodle_group_id = $this->find_moodle_group_for_schedule_group($main_record['Группа'], $moodle_groups);
            
            // Выбираем основной и дополнительный экзамен в текущей группе
            $primary_exam = reset($group_timestamps);
            $additional_exam = (count($group_timestamps) > 1) ? $group_timestamps[1] : null;
            
            mtrace("    ВЫБРАННЫЕ ЭКЗАМЕНЫ ДЛЯ ТЕКУЩЕЙ ГРУППЫ ($academic_year, $session):");
            mtrace("      Основной экзамен: " . date('d.m.Y H:i', $primary_exam));
            if ($additional_exam && $additional_exam != $primary_exam) {
                mtrace("      Дополнительный экзамен: " . date('d.m.Y H:i', $additional_exam));
            } else {
                mtrace("      Дополнительный экзамен: отсутствует");
                $additional_exam = null;
            }
            
            // Ищем ВСЕ итоговые тесты в найденном курсе
            mtrace("    ПОИСК ВСЕХ ИТОГОВЫХ ТЕСТОВ");
            $quizzes = $this->find_all_final_quizzes_in_course($course->id);
            if (empty($quizzes)) {
                mtrace("    СТАТУС: Итоговые тесты не найдены в курсе");
                continue; // Переходим к следующей группе экзаменов
            }
            
            // Ищем ВСЕ задания в курсе
            mtrace("    ПОИСК ВСЕХ ЗАДАНИЙ В КУРСЕ");
            $all_assignments = $this->find_assignment_modules($course->id);
            
            // АВТОМАТИЧЕСКАЯ ГРУППИРОВКА тестов с заданиями
            $quiz_assignment_groups = $this->improved_group_quizzes_with_assignments($course->id, $quizzes, $all_assignments);
            
            mtrace("    ОБРАБОТКА СГРУППИРОВАННЫХ ТЕСТОВ:");
            
            // Обрабатываем каждую группу тест+задания
            foreach ($quiz_assignment_groups as $quiz_id => $assignments) {
                // Находим объект теста
                $quiz = null;
                foreach ($quizzes as $q) {
                    if ($q->id == $quiz_id) {
                        $quiz = $q;
                        break;
                    }
                }
                
                if (!$quiz) {
                    mtrace("      ОШИБКА: Тест с ID $quiz_id не найден");
                    continue;
                }
                
                mtrace("      ОБРАБОТКА ТЕСТА: $quiz->name (ID: $quiz->id)");
                mtrace("        Назначенных практик: " . count($assignments['practice_ids']));
                mtrace("        Назначенных контрольных: " . count($assignments['control_ids']));
                
                // Обновляем условия доступности теста с учетом ВСЕХ дат экзаменов И ГРУППЫ
                $result = $this->update_quiz_availability_with_multiple_exams_and_group(
                    $quiz, 
                    $primary_exam, 
                    $additional_exam, 
                    $course->id, 
                    $assignments,
                    $moodle_group_id
                );
                
                if ($result) {
                    $total_processed++;
                    $updated_info = "{$main_record['Группа']} - {$main_record['Дисциплина']} - $course->fullname - $quiz->name - $academic_year ($session, $course_year курс)";
                    $updated_quizzes[] = $updated_info;
                    mtrace("      СТАТУС: Успешно обновлен");
                } else {
                    mtrace("      СТАТУС: Ошибка обновления");
                }
            }
        }
        
        $step_time = microtime(true) - $step_start;
        
        mtrace("  ИТОГИ ОБРАБОТКИ ГРУППЫ:");
        mtrace("    Групп экзаменов по годам/сессиям: " . count($grouped_exams_by_year));
        mtrace("    Успешно обновлено тестов: $total_processed");
        mtrace("    ВРЕМЯ ОБРАБОТКИ: " . round($step_time, 3) . " секунд");
        
        return ['processed' => $total_processed, 'updated_quizzes' => $updated_quizzes];
    }
    
    // ===========================================================================================
    // МЕТОДЫ ДЛЯ РАБОТЫ С ГРУППАМИ
    // ===========================================================================================
    
    /**
     * Получить все группы Moodle в курсе
     */
    private function get_moodle_groups_in_course($course_id) {
        global $DB;
        
        $groups = $DB->get_records('groups', ['courseid' => $course_id], 'name');
        
        $result = [];
        foreach ($groups as $group) {
            $result[$group->id] = $group->name;
            mtrace("    ГРУППА MOODLE: '$group->name' (ID: $group->id)");
        }
        
        return $result;
    }
    
    /**
     * Сопоставить текущую группу с группой Moodle
     */
    private function find_moodle_group_for_schedule_group($schedule_group_name, $moodle_groups) {
        foreach ($moodle_groups as $group_id => $group_name) {
            // Ищем группу, содержащую название группы из расписания
            if (strpos($group_name, $schedule_group_name) !== false) {
                mtrace("    СОПОСТАВЛЕНИЕ: $schedule_group_name -> MOODLE группа '$group_name' (ID: $group_id)");
                return $group_id;
            }
        }
        
        mtrace("    ВНИМАНИЕ: $schedule_group_name -> НЕ НАЙДЕНА в Moodle");
        return null;
    }
    
    /**
     * Создание условий доступности с ГРУППОВЫМИ ограничениями - УЛУЧШЕННАЯ ВЕРСИЯ
     * Добавляет (а не заменяет) группу и её условия доступа
     */
    private function create_availability_conditions_with_overlapping_group_times(
        $primary_exam_start, 
        $primary_exam_end, 
        $additional_exam_start, 
        $additional_exam_end, 
        $forever_access_from, 
        $existing_conditions, 
        $completion_conditions,
        $moodle_group_id
    ) {
        mtrace("        СОЗДАНИЕ УСЛОВИЙ С ПЕРЕСЕКАЮЩИМИСЯ ВРЕМЕНАМИ ДЛЯ ГРУПП:");
        mtrace("          Новая группа Moodle ID: " . ($moodle_group_id ?: 'НЕ НАЙДЕНА'));
        mtrace("          Основной экзамен: " . date('d.m.Y H:i', $primary_exam_start) . " - " . date('H:i', $primary_exam_end));
        
        // Создаем временные условия для НОВОЙ группы
        $new_group_date_conditions = [];
        
        // 1. ОСНОВНОЙ ЭКЗАМЕН
        $new_group_date_conditions[] = [
            "op" => "&",
            "c" => [
                ["type" => "date", "d" => ">=", "t" => $primary_exam_start],
                ["type" => "date", "d" => "<", "t" => $primary_exam_end]
            ]
        ];
        
        // 2. ДОПОЛНИТЕЛЬНЫЙ ЭКЗАМЕН (если есть)
        if ($additional_exam_start && $additional_exam_start != $primary_exam_start) {
            $new_group_date_conditions[] = [
                "op" => "&",
                "c" => [
                    ["type" => "date", "d" => ">=", "t" => $additional_exam_start],
                    ["type" => "date", "d" => "<", "t" => $additional_exam_end]
                ]
            ];
            mtrace("          Дополнительный экзамен: " . date('d.m.Y H:i', $additional_exam_start) . " - " . date('H:i', $additional_exam_end));
        }
        
        // 3. НАВСЕГДА ПОСЛЕ
        $new_group_date_conditions[] = ["type" => "date", "d" => ">=", "t" => $forever_access_from];
        mtrace("          Навсегда с: " . date('d.m.Y H:i', $forever_access_from));
        
        // Создаем OR условие из всех временных периодов для новой группы
        $new_group_time_or = [
            "op" => "|",
            "c" => $new_group_date_conditions
        ];
        
        // Создаем полное условие для новой группы: Группа AND (Время1 OR Время2 OR НавсегдаС)
        $new_group_full_condition = null;
        if ($moodle_group_id) {
            $new_group_full_condition = [
                "op" => "&",
                "c" => [
                    ["type" => "group", "id" => $moodle_group_id],
                    $new_group_time_or
                ]
            ];
            mtrace("          [+] Создано полное условие для группы ID $moodle_group_id");
        }
        
        // Собираем ВСЕ существующие групповые условия (сохраняем их полностью)
        $existing_group_conditions = [];
        
        if (!empty($existing_conditions['group'])) {
            foreach ($existing_conditions['group'] as $group_condition) {
                $group_id = null;
                
                // Извлекаем ID группы из условия
                foreach ($group_condition['c'] as $subcondition) {
                    if (isset($subcondition['type']) && $subcondition['type'] === 'group' && isset($subcondition['id'])) {
                        $group_id = $subcondition['id'];
                        break;
                    }
                }
                
                // Пропускаем условия для текущей группы (они будут заменены)
                if ($group_id == $moodle_group_id) {
                    mtrace("          [-] Заменяем существующее условие для группы ID $group_id");
                    continue;
                }
                
                // Сохраняем условие для другой группы ПОЛНОСТЬЮ (включая их временные ограничения)
                $existing_group_conditions[] = $group_condition;
                mtrace("          [+] Сохранено существующее условие для группы ID $group_id (с временами)");
            }
        }
        
        // Сохраняем profile условия
        $preserved_profile_conditions = [];
        if (!empty($existing_conditions['profile'])) {
            foreach ($existing_conditions['profile'] as $profile_condition) {
                if (isset($profile_condition['type']) && 
                    $profile_condition['type'] === 'profile' && 
                    isset($profile_condition['sf']) && 
                    $profile_condition['sf'] === 'lastname') {
                    
                    $preserved_profile_conditions[] = $profile_condition;
                    mtrace("          [+] Сохранено profile-условие lastname");
                }
            }
        }
        
        // Собираем все групповые условия в одну OR группу
        $or_group_conditions = [];
        
        // Добавляем новое групповое условие
        if ($new_group_full_condition) {
            $or_group_conditions[] = $new_group_full_condition;
        }
        
        // Добавляем существующие групповые условия
        if (!empty($existing_group_conditions)) {
            $or_group_conditions = array_merge($or_group_conditions, $existing_group_conditions);
        }
        
        // Добавляем profile условия
        if (!empty($preserved_profile_conditions)) {
            $or_group_conditions = array_merge($or_group_conditions, $preserved_profile_conditions);
        }
        
        // Создаем основную структуру
        $main_conditions = [];
        
        // Добавляем completion условия
        if (!empty($completion_conditions)) {
            $main_conditions = array_merge($main_conditions, $completion_conditions);
            mtrace("          [+] COMPLETION условий: " . count($completion_conditions));
        }
        
        // Добавляем OR группу (группы+времена ИЛИ profile условия)
        if (!empty($or_group_conditions)) {
            if (count($or_group_conditions) == 1) {
                $main_conditions[] = $or_group_conditions[0];
            } else {
                $main_conditions[] = [
                    "op" => "|",
                    "c" => $or_group_conditions
                ];
            }
            mtrace("          [+] Добавлена OR группа с условиями доступа");
        }
        
        // Формируем showc массив
        $showc = [];
        // Показываем completion условия
        for ($i = 0; $i < count($completion_conditions); $i++) {
            $showc[] = true;
        }
        // Скрываем OR группу (групповые + временные условия)
        if (!empty($or_group_conditions)) {
            $showc[] = false;
        }
        
        mtrace("        ИТОГОВАЯ СТРУКТУРА С ПЕРЕСЕКАЮЩИМИСЯ ВРЕМЕНАМИ:");
        mtrace("          Completion условий: " . count($completion_conditions) . " (показаны)");
        mtrace("          Групповых блоков: " . count($or_group_conditions) . " (в OR группе)");
        mtrace("          Каждая группа имеет СВОИ временные условия");
        mtrace("          Всего условий в корневой AND-группе: " . count($main_conditions));
        
        return [
            "op" => "&",
            "c" => $main_conditions,
            "showc" => $showc
        ];
    }
    
    /**
     * Извлечь все существующие условия (profile, completion и group) из настроек доступности
     * @param string $availability_json
     * @return array ['profile' => array, 'completion' => array, 'group' => array]
     */
    private function extract_existing_conditions($availability_json) {
        if (empty($availability_json)) {
            return ['profile' => [], 'completion' => [], 'group' => []];
        }
        
        try {
            $availability = json_decode($availability_json, true);
            if (!$availability) {
                return ['profile' => [], 'completion' => [], 'group' => []];
            }
            
            $profile_conditions = [];
            $completion_conditions = [];
            $group_conditions = [];
            
            // Ищем существующую OR группу с группами и профилями
            if (isset($availability['c']) && is_array($availability['c'])) {
                foreach ($availability['c'] as $condition) {
                    if (isset($condition['type'])) {
                        if ($condition['type'] === 'profile') {
                            // Это профиль
                            $profile_conditions[] = $condition;
                        } elseif ($condition['type'] === 'completion') {
                            // Это completion
                            if (isset($condition['cm']) && $condition['cm'] > 0) {
                                $completion_conditions[] = $condition;
                            }
                        }
                    } elseif (isset($condition['op']) && $condition['op'] === '|' && isset($condition['c'])) {
                        // Это OR группа, ищем внутри неё групповые условия
                        foreach ($condition['c'] as $or_subcondition) {
                            if (isset($or_subcondition['op']) && $or_subcondition['op'] === '&' && isset($or_subcondition['c'])) {
                                // Проверяем, есть ли внутри группа
                                $has_group = false;
                                foreach ($or_subcondition['c'] as $and_subcondition) {
                                    if (isset($and_subcondition['type']) && $and_subcondition['type'] === 'group') {
                                        $has_group = true;
                                        break;
                                    }
                                }
                                
                                if ($has_group) {
                                    // Это группа+даты условие
                                    $group_conditions[] = $or_subcondition;
                                }
                            } elseif (isset($or_subcondition['type']) && $or_subcondition['type'] === 'profile') {
                                // Это профиль в OR группе
                                $profile_conditions[] = $or_subcondition;
                            }
                        }
                    }
                }
            }
            
            mtrace("        Найдено существующих условий:");
            mtrace("          Profile: " . count($profile_conditions));
            mtrace("          Completion: " . count($completion_conditions));
            mtrace("          Group: " . count($group_conditions));
            
            return [
                'profile' => $profile_conditions,
                'completion' => $completion_conditions,
                'group' => $group_conditions
            ];
        } catch (\Exception $e) {
            mtrace("    Ошибка парсинга существующих условий: " . $e->getMessage());
            return ['profile' => [], 'completion' => [], 'group' => []];
        }
    }
    
    /**
     * Обновление доступности теста с учетом группы и множественных экзаменов - УЛУЧШЕННАЯ ВЕРСИЯ
     */
    private function update_quiz_availability_with_multiple_exams_and_group($quiz, $primary_exam_timestamp, $additional_exam_timestamp, $course_id, $assignments, $moodle_group_id) {
        global $DB;
        
        $primary_exam_end = $primary_exam_timestamp + (2 * 60 * 60); // +2 часа на основной экзамен
        
        // Определяем временные рамки
        if ($additional_exam_timestamp && $additional_exam_timestamp != $primary_exam_timestamp) {
            $additional_exam_end = $additional_exam_timestamp + (2 * 60 * 60); // +2 часа на дополнительный экзамен
            $forever_access_from = $additional_exam_timestamp + (24 * 60 * 60); // На следующий день после дополнительного
            
            mtrace("        РЕЖИМ: ДВА ЭКЗАМЕНА С ГРУППОЙ");
            mtrace("          Основной: " . date('d.m.Y H:i', $primary_exam_timestamp) . " - " . date('H:i', $primary_exam_end));
            mtrace("          Дополнительный: " . date('d.m.Y H:i', $additional_exam_timestamp) . " - " . date('H:i', $additional_exam_end));
            mtrace("          Навсегда с: " . date('d.m.Y H:i', $forever_access_from));
        } else {
            $additional_exam_timestamp = null;
            $additional_exam_end = null;
            $forever_access_from = $primary_exam_timestamp + (24 * 60 * 60); // На следующий день после основного
            
            mtrace("        РЕЖИМ: ОДИН ЭКЗАМЕН С ГРУППОЙ");
            mtrace("          Основной: " . date('d.m.Y H:i', $primary_exam_timestamp) . " - " . date('H:i', $primary_exam_end));
            mtrace("          Навсегда с: " . date('d.m.Y H:i', $forever_access_from));
        }
        
        try {
            // Получаем course_module для теста
            $cm = $DB->get_record_sql("
                SELECT cm.* 
                FROM {course_modules} cm
                WHERE cm.course = ? AND cm.instance = ? AND cm.module = 18
            ", [$course_id, $quiz->id]);
            
            if (!$cm) {
                mtrace("        ОШИБКА: Course module не найден");
                return false;
            }
            
            // Получаем текущие условия доступности
            $current_availability = $cm->availability;
            mtrace("        Текущие условия: " . ($current_availability ? 'есть' : 'отсутствуют'));
            
            // Извлекаем существующие условия
            $existing_conditions = $this->extract_existing_conditions($current_availability);
            
            // Создаем completion условия только из валидных заданий
            $valid_practice_ids = [];
            $valid_control_ids = [];
            
            // Проверяем существование каждого задания
            foreach ($assignments['practice_ids'] as $cm_id) {
                if ($DB->record_exists('course_modules', ['id' => $cm_id])) {
                    $valid_practice_ids[] = $cm_id;
                } else {
                    mtrace("        ПРЕДУПРЕЖДЕНИЕ: Практика с CM ID $cm_id не существует");
                }
            }
            
            foreach ($assignments['control_ids'] as $cm_id) {
                if ($DB->record_exists('course_modules', ['id' => $cm_id])) {
                    $valid_control_ids[] = $cm_id;
                } else {
                    mtrace("        ПРЕДУПРЕЖДЕНИЕ: Контрольная с CM ID $cm_id не существует");
                }
            }
            
            // Обновляем список заданий только валидными
            $assignments['practice_ids'] = $valid_practice_ids;
            $assignments['control_ids'] = $valid_control_ids;
            
            mtrace("        ВАЛИДНЫЕ ЗАДАНИЯ:");
            mtrace("          Практик: " . count($valid_practice_ids));
            mtrace("          Контрольных: " . count($valid_control_ids));
            
            // Создаем completion условия для переданных заданий
            $completion_conditions = $this->create_completion_conditions(
                $assignments['practice_ids'], 
                $assignments['control_ids']
            );
            
            // Обновляем условия для группы
            $new_availability = $this->create_availability_conditions_with_overlapping_group_times(
                $primary_exam_timestamp,
                $primary_exam_end,
                $additional_exam_timestamp,
                $additional_exam_end,
                $forever_access_from,
                $existing_conditions,
                $completion_conditions,
                $moodle_group_id
            );
            
            $new_availability_json = json_encode($new_availability, JSON_UNESCAPED_UNICODE);
            
            // Проверяем необходимость обновления
            if ($current_availability === $new_availability_json) {
                mtrace("        СТАТУС: Условия актуальны, обновление не требуется");
                return true;
            }
            
            // Обновляем в базе данных
            mtrace("        ОБНОВЛЕНИЕ: Сохранение групповых условий в базу данных");
            
            $update_result = $DB->set_field('course_modules', 'availability', $new_availability_json, ['id' => $cm->id]);
            
            if ($update_result) {
                mtrace("        РЕЗУЛЬТАТ: Групповые условия доступности установлены");
                mtrace("        НОВЫЕ УСЛОВИЯ: " . $new_availability_json);
                
                // Сбрасываем старые временные ограничения
                $DB->set_field('quiz', 'timeopen', 0, ['id' => $quiz->id]);
                $DB->set_field('quiz', 'timeclose', 0, ['id' => $quiz->id]);
                mtrace("        ОЧИСТКА: Старые временные ограничения сброшены");
                
                // Очищаем кеш курса
                rebuild_course_cache($course_id, true);
                mtrace("        КЕШИРОВАНИЕ: Кеш курса обновлен");
                
                return true;
            } else {
                mtrace("        ОШИБКА: Не удалось обновить условия в базе данных");
                return false;
            }
            
        } catch (\Exception $e) {
            mtrace("        ИСКЛЮЧЕНИЕ: " . $e->getMessage());
            mtrace("        ФАЙЛ: " . $e->getFile() . ":" . $e->getLine());
            return false;
        }
    }
    
    /**
     * Найти ТОЛЬКО релевантный курс по строгим критериям
     * @param string $group_name
     * @param string $subject_name
     * @param int $course_year Год обучения (1-9)
     * @param string $academic_year Например: "2024-2025"
     * @param string $session "зимняя" или "летняя"
     * @return object|false
     */
    private function find_exact_course($group_name, $subject_name, $course_year, $academic_year, $session) {
        global $DB;
        
        mtrace("    СТРОГИЙ ПОИСК курса:");
        mtrace("      Группа: $group_name");
        mtrace("      Дисциплина: $subject_name");
        mtrace("      Год обучения: $course_year курс");
        mtrace("      Учебный год: $academic_year");
        mtrace("      Сессия: $session");
        
        // Формируем паттерны для строгого поиска
        $group_pattern = '%' . $DB->sql_like_escape($group_name) . '%';
        $subject_pattern = '%' . $DB->sql_like_escape($subject_name) . '%';
        $academic_year_pattern = '%' . $DB->sql_like_escape($academic_year) . '%';
        $session_pattern = '%' . $DB->sql_like_escape($session) . '%';
        $course_pattern = '%' . $course_year . ' курс%';
        
        $sql = "SELECT c.* 
                FROM {course} c 
                WHERE c.fullname LIKE :group_pattern 
                AND c.fullname LIKE :subject_pattern
                AND c.fullname LIKE :academic_year_pattern
                AND c.fullname LIKE :session_pattern
                AND c.fullname LIKE :course_pattern
                AND c.id > 1
                ORDER BY c.fullname";
        
        mtrace("    SQL УСЛОВИЯ:");
        mtrace("      Группа LIKE: $group_pattern");
        mtrace("      Дисциплина LIKE: $subject_pattern");
        mtrace("      Учебный год LIKE: $academic_year_pattern");
        mtrace("      Сессия LIKE: $session_pattern");
        mtrace("      Курс LIKE: $course_pattern");
        
        // Упрощаем фильтрацию
        mtrace("    ДОПОЛНИТЕЛЬНАЯ ФИЛЬТРАЦИЯ:");
        mtrace("      ИСКЛЮЧАЕТСЯ: Курсы с 'ДОТ' в названии");
        
        $all_courses = $DB->get_records_sql($sql, [
            'group_pattern' => $group_pattern,
            'subject_pattern' => $subject_pattern,
            'academic_year_pattern' => $academic_year_pattern,
            'session_pattern' => $session_pattern,
            'course_pattern' => $course_pattern
        ]);
        
        // Фильтруем только курсы с 'ДОТ'
        $courses = [];
        foreach ($all_courses as $course) {
            // Проверяем, содержит ли название курса "ДОТ" (с учетом регистра)
            if (strpos($course->fullname, 'ДОТ') !== false) {
                mtrace("      ИСКЛЮЧЕН: $course->fullname (содержит 'ДОТ')");
                continue; // Пропускаем ДОТ курсы
            }
            
            $courses[$course->id] = $course;
            mtrace("      ПОДХОДИТ: $course->fullname (ID: $course->id)");
        }
        
        mtrace("    РЕЗУЛЬТАТ ПОИСКА:");
        mtrace("      Найдено курсов до фильтрации: " . count($all_courses));
        mtrace("      Найдено курсов после фильтрации: " . count($courses));
        
        if (empty($courses)) {
            mtrace("    СТАТУС: Подходящие курсы не найдены");
            return false;
        }
        
        // Возвращаем первый найденный курс
        $selected_course = reset($courses);
        mtrace("    ВЫБРАН: $selected_course->fullname (ID: $selected_course->id)");
        
        return $selected_course;
    }
    
    /**
     * Обработать одну запись экзамена - ВЕРСИЯ С АВТОМАТИЧЕСКОЙ ГРУППИРОВКОЙ
     * @param array $record
     * @return array ['processed' => int, 'updated_quizzes' => array]
     */
    private function process_exam_record($record) {
        global $DB;
        
        $step_start = microtime(true);
        $total_processed = 0;
        $updated_quizzes = [];
        
        mtrace("  НАЧАЛО ОБРАБОТКИ ЗАПИСИ");
        mtrace("    Группа: {$record['Группа']}");
        mtrace("    Дисциплина: {$record['Дисциплина']}");
        mtrace("    Курс: {$record['Курс']}");
        mtrace("    Дата экзамена: {$record['ДатаНачала']}");
        
        // Парсим год обучения из расписания
        $course_year = $this->parse_course_year($record['Курс']);
        if ($course_year === false) {
            mtrace("  СТАТУС: Ошибка парсинга года обучения");
            return ['processed' => 0, 'updated_quizzes' => []];
        }
        
        // Парсим дату и время экзамена
        mtrace("  ПАРСИНГ ДАТЫ ЭКЗАМЕНА");
        $exam_timestamp = $this->parse_exam_datetime($record['ДатаНачала']);
        if (!$exam_timestamp) {
            mtrace("  СТАТУС: Ошибка парсинга даты экзамена");
            return ['processed' => 0, 'updated_quizzes' => []];
        }
        
        // Определяем учебный год и сессию
        $academic_info = $this->determine_academic_year_and_session($exam_timestamp, $record);
        
        // Ищем точно соответствующий курс
        mtrace("  ПОИСК СООТВЕТСТВУЮЩЕГО КУРСА");
        $course = $this->find_exact_course(
            $record['Группа'], 
            $record['Дисциплина'], 
            $course_year,
            $academic_info['academic_year'],
            $academic_info['session']
        );
        
        if (!$course) {
            mtrace("  СТАТУС: Соответствующий курс не найден");
            mtrace("  ПРИЧИНА: Отсутствует курс для $course_year курса, {$academic_info['academic_year']} учебного года, {$academic_info['session']} сессии");
            return ['processed' => 0, 'updated_quizzes' => []];
        }
        
        // НОВОЕ: Получаем все группы Moodle в найденном курсе
        $moodle_groups = $this->get_moodle_groups_in_course($course->id);
        
        // НОВОЕ: Сопоставляем группу из расписания с группой Moodle
        $moodle_group_id = $this->find_moodle_group_for_schedule_group($record['Группа'], $moodle_groups);
        
        // Ищем ВСЕ итоговые тесты в найденном курсе
        mtrace("  ПОИСК ВСЕХ ИТОГОВЫХ ТЕСТОВ");
        $quizzes = $this->find_all_final_quizzes_in_course($course->id);
        if (empty($quizzes)) {
            mtrace("  СТАТУС: Итоговые тесты не найдены в курсе");
            mtrace("  КУРС: $course->fullname");
            return ['processed' => 0, 'updated_quizzes' => []];
        }
        
        // Ищем ВСЕ задания в курсе
        mtrace("  ПОИСК ВСЕХ ЗАДАНИЙ В КУРСЕ");
        $all_assignments = $this->find_assignment_modules($course->id);
        
        // АВТОМАТИЧЕСКАЯ ГРУППИРОВКА тестов с заданиями - используем новый метод
        $quiz_assignment_groups = $this->improved_group_quizzes_with_assignments($course->id, $quizzes, $all_assignments);
        
        mtrace("  ОБРАБОТКА СГРУППИРОВАННЫХ ТЕСТОВ:");
        
        // Обрабатываем каждую группу тест+задания
        foreach ($quiz_assignment_groups as $quiz_id => $assignments) {
            // Находим объект теста
            $quiz = null;
            foreach ($quizzes as $q) {
                if ($q->id == $quiz_id) {
                    $quiz = $q;
                    break;
                }
            }
            
            if (!$quiz) {
                mtrace("    ОШИБКА: Тест с ID $quiz_id не найден");
                continue;
            }
            
            mtrace("    ОБРАБОТКА ТЕСТА: $quiz->name (ID: $quiz->id)");
            mtrace("      Назначенных практик: " . count($assignments['practice_ids']));
            mtrace("      Назначенных контрольных: " . count($assignments['control_ids']));
            
            // ИЗМЕНЕНО: Обновляем условия доступности теста С ГРУППОЙ
            $result = $this->update_quiz_availability_with_assignments_and_group($quiz, $exam_timestamp, $course->id, $assignments, $moodle_group_id);
            
            if ($result) {
                $total_processed++;
                $updated_info = "{$record['Группа']} - {$record['Дисциплина']} - $course->fullname - $quiz->name";
                $updated_quizzes[] = $updated_info;
                mtrace("      СТАТУС: Успешно обновлен");
            } else {
                mtrace("      СТАТУС: Ошибка обновления");
            }
        }
        
        $step_time = microtime(true) - $step_start;
        
        mtrace("  ИТОГИ ОБРАБОТКИ ЗАПИСИ:");
        mtrace("    Найдено итоговых тестов: " . count($quizzes));
        mtrace("    Успешно обновлено: $total_processed");
        mtrace("    Ошибок обновления: " . (count($quizzes) - $total_processed));
        mtrace("    ВРЕМЯ ОБРАБОТКИ: " . round($step_time, 3) . " секунд");
        
        if ($total_processed > 0) {
            mtrace("  СТАТУС: Успешно обновлено тестов: $total_processed");
        } else {
            mtrace("  СТАТУС: Ни один тест не был обновлен");
        }
        
        return ['processed' => $total_processed, 'updated_quizzes' => $updated_quizzes];
    }
    
    /**
     * Обновление доступности теста с готовыми заданиями И ГРУППОЙ - УЛУЧШЕННАЯ ВЕРСИЯ
     */
    private function update_quiz_availability_with_assignments_and_group($quiz, $exam_timestamp, $course_id, $assignments, $moodle_group_id) {
        global $DB;
        
        $exam_end_timestamp = $exam_timestamp + (2 * 60 * 60); // +2 часа на экзамен
        $next_day_same_time = $exam_timestamp + (24 * 60 * 60); // Следующий день в то же время
        
        mtrace("        АНАЛИЗ ВРЕМЕНИ С ГРУППОЙ:");
        mtrace("          Группа Moodle ID: " . ($moodle_group_id ?: 'НЕ НАЙДЕНА'));
        mtrace("          Начало экзамена: " . date('Y-m-d H:i:s', $exam_timestamp));
        mtrace("          Конец экзамена: " . date('Y-m-d H:i:s', $exam_end_timestamp));
        mtrace("          Навсегда с: " . date('Y-m-d H:i:s', $next_day_same_time));
        
        try {
            // Получаем course_module для теста
            $cm = $DB->get_record_sql("
                SELECT cm.* 
                FROM {course_modules} cm
                WHERE cm.course = ? AND cm.instance = ? AND cm.module = 18
            ", [$course_id, $quiz->id]);
            
            if (!$cm) {
                mtrace("        ОШИБКА: Course module не найден");
                return false;
            }
            
            // Получаем текущие условия доступности
            $current_availability = $cm->availability;
            mtrace("        Текущие условия: " . ($current_availability ?: '(отсутствуют)'));
            
            // Извлекаем существующие условия (profile + completion + group)
            $existing_conditions = $this->extract_existing_conditions($current_availability);
            
            // Проверяем существование каждого задания
            $valid_practice_ids = [];
            $valid_control_ids = [];
            
            foreach ($assignments['practice_ids'] as $cm_id) {
                if ($DB->record_exists('course_modules', ['id' => $cm_id])) {
                    $valid_practice_ids[] = $cm_id;
                } else {
                    mtrace("        ПРЕДУПРЕЖДЕНИЕ: Практика с CM ID $cm_id не существует");
                }
            }
            
            foreach ($assignments['control_ids'] as $cm_id) {
                if ($DB->record_exists('course_modules', ['id' => $cm_id])) {
                    $valid_control_ids[] = $cm_id;
                } else {
                    mtrace("        ПРЕДУПРЕЖДЕНИЕ: Контрольная с CM ID $cm_id не существует");
                }
            }
            
            // Обновляем список заданий только валидными
            $assignments['practice_ids'] = $valid_practice_ids;
            $assignments['control_ids'] = $valid_control_ids;
            
            // Создаем completion условия для переданных заданий
            $completion_conditions = $this->create_completion_conditions(
                $assignments['practice_ids'], 
                $assignments['control_ids']
            );
            
            // Определяем новые ГРУППОВЫЕ условия доступности
            // С СОХРАНЕНИЕМ существующих групп и условий по фамилии
            $new_availability = $this->create_availability_conditions_with_overlapping_group_times(
                $exam_timestamp, 
                $exam_end_timestamp, 
                null, // additional_exam_start
                null, // additional_exam_end
                $next_day_same_time, 
                $existing_conditions,
                $completion_conditions,
                $moodle_group_id
            );
            
            $new_availability_json = json_encode($new_availability, JSON_UNESCAPED_UNICODE);
            
            // Проверяем необходимость обновления
            if ($current_availability === $new_availability_json) {
                mtrace("        СТАТУС: Условия актуальны, обновление не требуется");
                return true;
            }
            
            // Обновляем в базе данных
            mtrace("        ОБНОВЛЕНИЕ: Сохранение новых условий в базу данных");
            
            $update_result = $DB->set_field('course_modules', 'availability', $new_availability_json, ['id' => $cm->id]);
            
            if ($update_result) {
                mtrace("        РЕЗУЛЬТАТ: Условия доступности обновлены успешно");
                mtrace("        НОВЫЕ УСЛОВИЯ: " . $new_availability_json);
                
                // Сбрасываем старые временные ограничения
                $DB->set_field('quiz', 'timeopen', 0, ['id' => $quiz->id]);
                $DB->set_field('quiz', 'timeclose', 0, ['id' => $quiz->id]);
                mtrace("        ОЧИСТКА: Старые временные ограничения сброшены");
                
                // Очищаем кеш курса
                rebuild_course_cache($course_id, true);
                mtrace("        КЕШИРОВАНИЕ: Кеш курса обновлен");
                
                return true;
            } else {
                mtrace("        ОШИБКА: Не удалось обновить условия в базе данных");
                return false;
            }
            
        } catch (\Exception $e) {
            mtrace("        ИСКЛЮЧЕНИЕ: " . $e->getMessage());
            mtrace("        ФАЙЛ: " . $e->getFile() . ":" . $e->getLine());
            return false;
        }
    }
    
    /**
     * Найти ВСЕ итоговые тесты в курсе - ИСПРАВЛЕННАЯ ВЕРСИЯ
     * @param int $course_id
     * @return array Массив всех найденных итоговых тестов
     */
    private function find_all_final_quizzes_in_course($course_id) {
        global $DB;
        
        mtrace("    Поиск ВСЕХ итоговых тестов в курсе ID: $course_id");
        
        // ИСПРАВЛЕННЫЙ SQL запрос с правильным ID модуля
        $sql = "SELECT q.*, cm.id as cmid
                FROM {course_modules} cm
                JOIN {quiz} q ON q.id = cm.instance
                WHERE cm.course = :course_id 
                AND cm.module = 18
                AND cm.deletioninprogress = 0
                AND LOWER(q.name) LIKE '%итоговый тест%'";
        
        $quizzes = $DB->get_records_sql($sql, ['course_id' => $course_id]);
        
        mtrace("    Найдено итоговых тестов: " . count($quizzes));
        
        if (!empty($quizzes)) {
            // Показываем все найденные итоговые тесты
            mtrace("    НАЙДЕННЫЕ ИТОГОВЫЕ ТЕСТЫ:");
            foreach ($quizzes as $quiz) {
                mtrace("      - '$quiz->name' (ID: $quiz->id)");
            }
            
            return array_values($quizzes);
        }
        
        // Покажем все тесты в курсе для отладки
        mtrace("    Все тесты в курсе:");
        $all_sql = "SELECT q.name, q.id
                    FROM {course_modules} cm
                    JOIN {quiz} q ON q.id = cm.instance
                    WHERE cm.course = :course_id 
                    AND cm.module = 18
                    AND cm.deletioninprogress = 0";
        
        $all_quizzes = $DB->get_records_sql($all_sql, ['course_id' => $course_id]);
        
        if (empty($all_quizzes)) {
            mtrace("      (нет тестов в курсе)");
        } else {
            foreach ($all_quizzes as $quiz) {
                mtrace("      - '$quiz->name' (ID: $quiz->id)");
            }
        }
        
        return [];
    }
    
    /**
     * Парсить дату и время экзамена
     * @param string $datetime_str Формат: "09.01.2024 8:10:00"
     * @return int|false timestamp или false при ошибке
     */
    private function parse_exam_datetime($datetime_str) {
        mtrace("    Парсинг даты: '$datetime_str'");
        
        // Парсим дату в формате "09.01.2024 8:10:00"
        $parts = explode(' ', trim($datetime_str));
        if (count($parts) !== 2) {
            mtrace("    ОШИБКА: Неверный формат: ожидается 'дата время'");
            return false;
        }
        
        $date_parts = explode('.', $parts[0]);
        $time_parts = explode(':', $parts[1]);
        
        if (count($date_parts) !== 3 || count($time_parts) !== 3) {
            mtrace("    ОШИБКА: Неверный формат даты или времени");
            return false;
        }
        
        $day = (int)$date_parts[0];
        $month = (int)$date_parts[1];
        $year = (int)$date_parts[2];
        $hour = (int)$time_parts[0];
        $minute = (int)$time_parts[1];
        $second = (int)$time_parts[2];
        
        mtrace("    Компоненты: $day.$month.$year $hour:$minute:$second");
        
        $timestamp = mktime($hour, $minute, $second, $month, $day, $year);
        
        if ($timestamp === false) {
            mtrace("    ОШИБКА: Ошибка создания timestamp");
            return false;
        }
        
        mtrace("    СТАТУС: Timestamp: $timestamp (" . date('Y-m-d H:i:s', $timestamp) . ")");
        return $timestamp;
    }
    
    /**
     * Найти ID модулей для практик и контрольных работ в курсе - ИСПРАВЛЕННАЯ ВЕРСИЯ
     * @param int $course_id
     * @return array ['practice_ids' => array, 'control_ids' => array]
     */
    private function find_assignment_modules($course_id) {
        global $DB;
        
        mtrace("    Поиск модулей заданий в курсе ID: $course_id");
        
        // Ищем все активности в курсе (assignments, quizzes и другие)
        $sql = "SELECT cm.id, cm.module, cm.instance, m.name as module_name
                FROM {course_modules} cm
                JOIN {modules} m ON m.id = cm.module
                WHERE cm.course = :course_id 
                AND cm.deletioninprogress = 0
                AND m.visible = 1";
        
        $modules = $DB->get_records_sql($sql, ['course_id' => $course_id]);
        
        $practice_ids = [];
        $control_ids = [];
        
        foreach ($modules as $cm) {
            $activity_name = '';
            
            // Получаем название активности в зависимости от типа модуля
            switch ($cm->module_name) {
                case 'assign':
                    $activity = $DB->get_record('assign', ['id' => $cm->instance], 'name');
                    $activity_name = $activity ? $activity->name : '';
                    break;
                case 'quiz':
                    $activity = $DB->get_record('quiz', ['id' => $cm->instance], 'name');
                    $activity_name = $activity ? $activity->name : '';
                    break;
                case 'forum':
                    $activity = $DB->get_record('forum', ['id' => $cm->instance], 'name');
                    $activity_name = $activity ? $activity->name : '';
                    break;
                case 'workshop':
                    $activity = $DB->get_record('workshop', ['id' => $cm->instance], 'name');
                    $activity_name = $activity ? $activity->name : '';
                    break;
                default:
                    // Для других типов модулей можно добавить поддержку при необходимости
                    continue 2;
            }
            
            if (empty($activity_name)) {
                continue;
            }
            
            $activity_name_lower = mb_strtolower($activity_name);
            
            // Проверяем, является ли это практикой
            if (strpos($activity_name_lower, 'практическ') !== false) {
                $practice_ids[] = $cm->id;
                mtrace("      ПРАКТИКА: '$activity_name' (CM ID: $cm->id, модуль: $cm->module_name)");
            }
            
            // Проверяем, является ли это контрольной работой (но НЕ курсовой)
            if (strpos($activity_name_lower, 'контрольн') !== false && 
                strpos($activity_name_lower, 'курсов') === false) {
                $control_ids[] = $cm->id;
                mtrace("      КОНТРОЛЬНАЯ: '$activity_name' (CM ID: $cm->id, модуль: $cm->module_name)");
            }
        }
        
        mtrace("    ИТОГО найдено:");
        mtrace("      Практик: " . count($practice_ids));
        mtrace("      Контрольных: " . count($control_ids));
        
        return [
            'practice_ids' => $practice_ids,
            'control_ids' => $control_ids
        ];
    }
    
    /**
     * Получить название активности по ID course_module
     * @param int $cm_id
     * @return string
     */
    private function get_activity_name($cm_id) {
        global $DB;
        
        $cm = $DB->get_record('course_modules', ['id' => $cm_id]);
        if (!$cm) return '';
        
        $module = $DB->get_record('modules', ['id' => $cm->module]);
        if (!$module) return '';
        
        switch ($module->name) {
            case 'assign':
                $activity = $DB->get_record('assign', ['id' => $cm->instance], 'name');
                return $activity ? $activity->name : '';
            case 'quiz':
                $activity = $DB->get_record('quiz', ['id' => $cm->instance], 'name');
                return $activity ? $activity->name : '';
            case 'forum':
                $activity = $DB->get_record('forum', ['id' => $cm->instance], 'name');
                return $activity ? $activity->name : '';
            case 'workshop':
                $activity = $DB->get_record('workshop', ['id' => $cm->instance], 'name');
                return $activity ? $activity->name : '';
            default:
                return '';
        }
    }
    
    /**
     * Создать условия completion для найденных заданий
     * @param array $practice_ids
     * @param array $control_ids
     * @return array
     */
    private function create_completion_conditions($practice_ids, $control_ids) {
        $completion_conditions = [];
        
        // Добавляем условия для практик
        foreach ($practice_ids as $cm_id) {
            $completion_conditions[] = [
                "type" => "completion",
                "cm" => $cm_id,
                "e" => 2  // 2 = must be completed with pass grade
            ];
        }
        
        // Добавляем условия для контрольных работ
        foreach ($control_ids as $cm_id) {
            $completion_conditions[] = [
                "type" => "completion", 
                "cm" => $cm_id,
                "e" => 2  // 2 = must be completed with pass grade
            ];
        }
        
        mtrace("        Создано completion условий: " . count($completion_conditions));
        
        return $completion_conditions;
    }
    
    /**
     * Парсить год обучения из текста
     * @param string $course_text Например: "Четвертый"
     * @return int|false Номер курса (1-9) или false при ошибке
     */
    private function parse_course_year($course_text) {
        $course_text = mb_strtolower(trim($course_text));
        
        $course_mapping = [
            'первый' => 1,
            'второй' => 2,
            'третий' => 3,
            'четвертый' => 4,
            'пятый' => 5,
            'шестой' => 6,
            'седьмой' => 7,
            'восьмой' => 8,
            'девятый' => 9
        ];
        
        foreach ($course_mapping as $word => $number) {
            if (strpos($course_text, $word) !== false) {
                mtrace("    ПАРСИНГ: '$course_text' -> $number курс");
                return $number;
            }
        }
        
        mtrace("    ПРЕДУПРЕЖДЕНИЕ: Не удалось распарсить год обучения из '$course_text'");
        return false;
    }
    
    /**
     * Определить учебный год и сессию по дате экзамена
     * @param int $exam_timestamp
     * @return array ['academic_year' => '2024-2025', 'session' => 'летняя']
     */
    private function determine_academic_year_and_session($exam_timestamp, $exam_record = null) {
        $exam_month = (int)date('n', $exam_timestamp); // 1-12
        
        // ОСНОВНОЕ ИСПРАВЛЕНИЕ: Используем готовое поле УчебныйГод из данных!
        $academic_year_from_data = null;
        if (!empty($exam_record['УчебныйГод'])) {
            // Преобразуем "2023 - 2024" в "2023-2024"
            $academic_year_from_data = str_replace(' - ', '-', trim($exam_record['УчебныйГод']));
            mtrace("    УЧЕБНЫЙ ГОД из данных: '{$exam_record['УчебныйГод']}' -> '$academic_year_from_data'");
        }
        
        // Определяем сессию по РЕАЛЬНОЙ дате экзамена (это всегда точно)
        $session_by_date = null;
        if ($exam_month >= 9) {
            // Сентябрь-декабрь: зимняя сессия
            $session_by_date = 'зимняя';
        } else if ($exam_month >= 1 && $exam_month <= 2) {
            // Январь-февраль: зимняя сессия
            $session_by_date = 'зимняя';
        } else {
            // Март-август: летняя сессия
            $session_by_date = 'летняя';
        }
        
        // Пытаемся извлечь курс и сессию из ПериодКонтроля для верификации
        $course_year_from_period = null;
        $session_from_period = null;
        
        if (!empty($exam_record['ПериодКонтроля'])) {
            $period_control = mb_strtolower($exam_record['ПериодКонтроля']);
            
            // Извлекаем курс
            $course_year_from_period = $this->extract_course_year_from_period_control($period_control);
            
            // Извлекаем сессию из ПериодКонтроля для верификации
            if (strpos($period_control, 'зимняя сессия') !== false) {
                $session_from_period = 'зимняя';
            } elseif (strpos($period_control, 'летняя сессия') !== false) {
                $session_from_period = 'летняя';
            }
        }
        
        // Определяем итоговую сессию - приоритет у даты экзамена
        $final_session = $session_by_date;
        
        // Проверяем соответствие сессии из ПериодКонтроля и реальной даты
        if ($session_from_period && $session_from_period !== $session_by_date) {
            mtrace("    ПРЕДУПРЕЖДЕНИЕ: Несоответствие сессий! ПериодКонтроля: '$session_from_period', по дате: '$session_by_date'. Приоритет у даты.");
        }
        
        // Fallback для учебного года если поле отсутствует
        $final_academic_year = $academic_year_from_data;
        if (!$final_academic_year) {
            $exam_year = (int)date('Y', $exam_timestamp);
            if ($exam_month >= 9) {
                $final_academic_year = $exam_year . '-' . ($exam_year + 1);
            } else {
                $final_academic_year = ($exam_year - 1) . '-' . $exam_year;
            }
            mtrace("    FALLBACK: Учебный год высчитан по дате: $final_academic_year");
        }
        
        mtrace("    ИТОГОВЫЙ РЕЗУЛЬТАТ: " . date('d.m.Y', $exam_timestamp) . " -> $final_academic_year учебный год, $final_session сессия" . 
               ($course_year_from_period ? ", $course_year_from_period курс" : ", курс не определен"));
        
        return [
            'academic_year' => $final_academic_year,
            'session' => $final_session,
            'course_year' => $course_year_from_period
        ];
    }

    /**
     * Извлечь номер курса из поля ПериодКонтроля
     * @param string $period_control Например: "зимняя сессия - 2 курс"
     * @return int|null Номер курса или null если не найден
     */
    private function extract_course_year_from_period_control($period_control) {
        // Ищем паттерн "число курс" в строке
        if (preg_match('/(\d+)\s*курс/ui', $period_control, $matches)) {
            $course_number = (int)$matches[1];
            mtrace("      ИЗВЛЕЧЕН КУРС из ПериодКонтроля: $course_number");
            return $course_number;
        }
        
        // Ищем паттерн "курс число"
        if (preg_match('/курс\s*(\d+)/ui', $period_control, $matches)) {
            $course_number = (int)$matches[1];
            mtrace("      ИЗВЛЕЧЕН КУРС из ПериодКонтроля: $course_number");
            return $course_number;
        }
        
        // Ищем словесное обозначение курса
        $course_words = [
            'первый' => 1, '1-й' => 1, 'i' => 1,
            'второй' => 2, '2-й' => 2, 'ii' => 2,
            'третий' => 3, '3-й' => 3, 'iii' => 3,
            'четвертый' => 4, '4-й' => 4, 'iv' => 4,
            'пятый' => 5, '5-й' => 5, 'v' => 5,
            'шестой' => 6, '6-й' => 6, 'vi' => 6
        ];
        
        foreach ($course_words as $word => $number) {
            if (strpos($period_control, $word) !== false) {
                mtrace("      ИЗВЛЕЧЕН КУРС из ПериодКонтроля (словесно): $number");
                return $number;
            }
        }
        
        mtrace("      КУРС НЕ НАЙДЕН в ПериодКонтроля: '$period_control'");
        return null;
    }
    
    /**
     * Форматирование размера в читаемый вид
     */
    private function format_bytes($size, $precision = 2) {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        
        for ($i = 0; $size > 1024 && $i < count($units) - 1; $i++) {
            $size /= 1024;
        }
        
        return round($size, $precision) . ' ' . $units[$i];
    }
    
    /**
     * Получить примерную доступную память системы
     * @return int
     */
    private function get_available_memory() {
        $memory_limit = ini_get('memory_limit');
        
        if ($memory_limit === '-1') {
            // Нет лимита, возвращаем большое значение
            return 2 * 1024 * 1024 * 1024; // 2GB
        }
        
        // Парсим лимит памяти
        $value = intval($memory_limit);
        $unit = strtoupper(substr($memory_limit, -1));
        
        switch ($unit) {
            case 'G':
                $value *= 1024 * 1024 * 1024;
                break;
            case 'M':
                $value *= 1024 * 1024;
                break;
            case 'K':
                $value *= 1024;
                break;
        }
        
        // Возвращаем доступную память (лимит минус используемая)
        return max(0, $value - memory_get_usage());
    }
    
    /**
     * Логирование финальных результатов
     */
    private function log_final_results($processed, $errors, $updated_quizzes, $starttime, $predbqueries) {
        global $DB;
        
        $execution_time = microtime(true) - $starttime;
        $db_queries = $DB->perf_get_queries() - $predbqueries;
        $final_memory = memory_get_usage();
        $peak_memory = memory_get_peak_usage();
        
        mtrace("===============================================================================");
        mtrace("                        СИНХРОНИЗАЦИЯ ЗАВЕРШЕНА");
        mtrace("===============================================================================");
        mtrace("СТАТИСТИКА ВЫПОЛНЕНИЯ:");
        mtrace("  Успешно обработано: $processed");
        mtrace("  Ошибок: $errors");
        mtrace("  Общее время выполнения: " . round($execution_time, 2) . " секунд");
        mtrace("  Выполнено DB запросов: $db_queries");
        mtrace("  Использование памяти: " . $this->format_bytes($final_memory));
        mtrace("  Пиковое использование памяти: " . $this->format_bytes($peak_memory));
        
        if ($processed + $errors > 0) {
            mtrace("  Среднее время на запись: " . round($execution_time / ($processed + $errors), 3) . " секунд");
        }
        
        if (!empty($updated_quizzes)) {
            mtrace("");
            mtrace("ОБНОВЛЕННЫЕ ТЕСТЫ:");
            foreach ($updated_quizzes as $quiz_info) {
                mtrace("  - $quiz_info");
            }
        }
        
        mtrace("");
        mtrace("Время завершения: " . date('Y-m-d H:i:s'));
        mtrace("===============================================================================");
    }
    
    /**
     * Логирование статистики завершения
     */
    private function log_completion_stats($starttime, $predbqueries) {
        global $DB;
        
        $execution_time = microtime(true) - $starttime;
        $db_queries = $DB->perf_get_queries() - $predbqueries;
        
        mtrace("===============================================================================");
        mtrace("                    ЗАДАЧА ЗАВЕРШЕНА БЕЗ ИЗМЕНЕНИЙ");
        mtrace("===============================================================================");
        mtrace("Время выполнения: " . round($execution_time, 2) . " секунд");
        mtrace("DB запросов: $db_queries");
        mtrace("Использовано памяти: " . $this->format_bytes(memory_get_usage()));
        mtrace("===============================================================================");
    }
}
