<?php
declare(strict_types=1);

/**
 * Импорт официальной выписки СТД-Р (электронная трудовая) в Core Postgres.
 *
 * Usage:
 *   php scripts/import_labor_book_extract.php [path/to.pdf]
 *
 * Таблицы:
 *   labor_book_extracts — документ (BYTEA + путь к файлу + ФИО/СНИЛС)
 *   labor_book_records  — записи приёма/увольнения/перевода + периоды до 31.12.2019
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

use JobSearch\Infrastructure\Resume\PgsqlLaborBookStore;

$defaultPdf = $root . '/data/documents/labor_book/PFR_STD_R_Pavlov_AV_2026-07-01.pdf';
$pdfPath = $argv[1] ?? $defaultPdf;
$pdfPath = is_string($pdfPath) ? $pdfPath : $defaultPdf;
if (!is_readable($pdfPath)) {
    fwrite(STDERR, "PDF не найден: {$pdfPath}\n");
    exit(1);
}

$bytes = file_get_contents($pdfPath);
if ($bytes === false || $bytes === '' || !str_starts_with($bytes, '%PDF')) {
    fwrite(STDERR, "Не PDF или пустой файл: {$pdfPath}\n");
    exit(1);
}

$store = PgsqlLaborBookStore::fromProjectRoot($root);

$person = [
    'last_name' => 'ПАВЛОВ',
    'first_name' => 'АЛЕКСЕЙ',
    'middle_name' => 'ВАСИЛЬЕВИЧ',
    'birth_date' => '1985-02-14',
    'snils' => '133-628-264 53',
    'electronic_labor_statement_on' => '2021-10-04',
    'issued_on' => '2026-07-01',
];

/** @var list<array<string, mixed>> $std */
$std = [
    [
        'seq_no' => 1,
        'employer_name' => 'ООО «МГК «СВЕТОВЫЕ ТЕХНОЛОГИИ»',
        'sfr_reg_number' => '087-309-064174',
        'event_date' => '2019-10-17',
        'event_type' => 'ПРИЕМ',
        'position_text' => 'Руководитель проектов. Служба аналитики и поддержки систем коммерческого блока.',
        'function_code' => null,
        'dismissal_reason' => null,
        'document_name' => 'Приказ',
        'document_date' => '2019-10-17',
        'document_number' => '72-л/с',
    ],
    [
        'seq_no' => 2,
        'employer_name' => 'ООО «МГК «СВЕТОВЫЕ ТЕХНОЛОГИИ»',
        'sfr_reg_number' => '087-309-064174',
        'event_date' => '2021-10-01',
        'event_type' => 'УВОЛЬНЕНИЕ',
        'position_text' => 'Руководитель проектов. Служба аналитики и поддержки систем коммерческого блока. Аналитики систем управления и организации',
        'function_code' => '2421.9',
        'dismissal_reason' => 'Пункт 3, Часть 1, Статья 77 ТК РФ (личное заявление от 20.09.2021)',
        'document_name' => 'Приказ',
        'document_date' => '2021-09-20',
        'document_number' => '47-л/с',
    ],
    [
        'seq_no' => 3,
        'employer_name' => 'ООО «АКТИВ-ТРЕЙД»',
        'sfr_reg_number' => '087-709-012729',
        'event_date' => '2021-10-04',
        'event_type' => 'ПРИЕМ',
        'position_text' => 'Руководитель отдела веб-разработки. Отдел веб-разработки.',
        'function_code' => '1330.5',
        'dismissal_reason' => null,
        'document_name' => 'Приказ',
        'document_date' => '2021-10-04',
        'document_number' => '12',
    ],
    [
        'seq_no' => 4,
        'employer_name' => 'ООО «АКТИВ-ТРЕЙД»',
        'sfr_reg_number' => '087-709-012729',
        'event_date' => '2022-10-21',
        'event_type' => 'УВОЛЬНЕНИЕ',
        'position_text' => null,
        'function_code' => null,
        'dismissal_reason' => 'Пункт 3, Часть 1, Статья 77 ТК РФ (по инициативе работника)',
        'document_name' => 'Приказ',
        'document_date' => '2022-10-21',
        'document_number' => '6',
    ],
    [
        'seq_no' => 5,
        'employer_name' => 'АО «СПАРГО ТЕХНОЛОГИИ»',
        'sfr_reg_number' => '087-315-007011',
        'event_date' => '2022-10-24',
        'event_type' => 'ПРИЕМ',
        'position_text' => 'Лидер по работе с людьми и процессами. Отдел программного обеспечения Суперапп.',
        'function_code' => '1330.5',
        'dismissal_reason' => null,
        'document_name' => 'Приказ',
        'document_date' => '2022-10-24',
        'document_number' => '346-к',
    ],
    [
        'seq_no' => 6,
        'employer_name' => 'АО «СПАРГО ТЕХНОЛОГИИ»',
        'sfr_reg_number' => '087-315-007011',
        'event_date' => '2023-04-26',
        'event_type' => 'УВОЛЬНЕНИЕ',
        'position_text' => 'Лидер по работе с людьми и процессами. Отдел программного обеспечения Суперапп.',
        'function_code' => '1330.5',
        'dismissal_reason' => 'Пункт 5, Часть 1, Статья 77 ТК РФ (перевод к другому работодателю)',
        'document_name' => 'Приказ',
        'document_date' => '2023-04-26',
        'document_number' => '139-к',
    ],
    [
        'seq_no' => 7,
        'employer_name' => 'ООО «ЗДРАВСИТИ»',
        'sfr_reg_number' => '087-315-017521',
        'event_date' => '2023-04-27',
        'event_type' => 'ПРИЕМ',
        'position_text' => 'Менеджер команды развития пациентских программ. Группа инженерной команды.',
        'function_code' => '3334.1',
        'dismissal_reason' => null,
        'document_name' => 'Приказ',
        'document_date' => '2023-04-27',
        'document_number' => '169К',
    ],
    [
        'seq_no' => 8,
        'employer_name' => 'ООО «ЗДРАВСИТИ»',
        'sfr_reg_number' => '087-315-017521',
        'event_date' => '2023-07-28',
        'event_type' => 'УВОЛЬНЕНИЕ',
        'position_text' => null,
        'function_code' => '3334.1',
        'dismissal_reason' => 'Пункт 3, Часть 1, Статья 77 ТК РФ (по инициативе работника)',
        'document_name' => 'Приказ',
        'document_date' => '2023-07-28',
        'document_number' => '289К',
    ],
    [
        'seq_no' => 9,
        'employer_name' => 'ООО «СМАРТ БЭТТЕРИЗ»',
        'sfr_reg_number' => '087-216-031655',
        'event_date' => '2023-08-04',
        'event_type' => 'ПРИЕМ',
        'position_text' => 'Руководитель веб-проектов. Отдел разработки.',
        'function_code' => '2513.5',
        'dismissal_reason' => null,
        'document_name' => 'Приказ',
        'document_date' => '2023-08-08',
        'document_number' => '1533 л/с',
    ],
    [
        'seq_no' => 10,
        'employer_name' => 'ООО «СМАРТ БЭТТЕРИЗ»',
        'sfr_reg_number' => '087-216-031655',
        'event_date' => '2023-08-08',
        'event_type' => 'ПЕРЕВОД',
        'position_text' => 'Руководитель веб-проектов. Отдел по развитию ВЕБ-продуктов.',
        'function_code' => '2513.5',
        'dismissal_reason' => null,
        'document_name' => 'Приказ',
        'document_date' => '2023-08-08',
        'document_number' => '1482/14 л/с',
    ],
    [
        'seq_no' => 11,
        'employer_name' => 'ООО «СМАРТ БЭТТЕРИЗ»',
        'sfr_reg_number' => '087-216-031655',
        'event_date' => '2025-02-27',
        'event_type' => 'УВОЛЬНЕНИЕ',
        'position_text' => 'Руководитель веб-проектов. Отдел по развитию ВЕБ-продуктов.',
        'function_code' => '2513.5',
        'dismissal_reason' => 'Пункт 1, Часть 1, Статья 77 ТК РФ (соглашение сторон)',
        'document_name' => 'Приказ',
        'document_date' => '2025-02-27',
        'document_number' => 'ЛС-40/у',
    ],
    [
        'seq_no' => 12,
        'employer_name' => 'ООО «ВЕКТОРТЕХ»',
        'sfr_reg_number' => '087-202-016986',
        'event_date' => '2025-09-22',
        'event_type' => 'ПРИЕМ',
        'position_text' => 'Руководитель направления по развитию корпоративного портала. Департамент информационных технологий, Отдел системного анализа. Дистанционная (удаленная) работа.',
        'function_code' => '1330.5',
        'dismissal_reason' => null,
        'document_name' => 'Приказ',
        'document_date' => '2025-09-22',
        'document_number' => '20',
    ],
    [
        'seq_no' => 13,
        'employer_name' => 'ООО «ВЕКТОРТЕХ»',
        'sfr_reg_number' => '087-202-016986',
        'event_date' => '2026-06-01',
        'event_type' => 'УВОЛЬНЕНИЕ',
        'position_text' => 'Руководитель направления по развитию корпоративного портала. Департамент информационных технологий, Отдел системного анализа.',
        'function_code' => '1330.5',
        'dismissal_reason' => 'Пункт 1, Часть 1, Статья 77 ТК РФ (соглашение сторон)',
        'document_name' => 'Приказ',
        'document_date' => '2026-06-01',
        'document_number' => '5',
    ],
];

/** @var list<array<string, mixed>> $history */
$history = [
    ['seq_no' => 1, 'employer_name' => 'Отделение по Самарскому району г. Самары УФК по Самарской области', 'sfr_reg_number' => '077-008-007208', 'period_from' => '2004-12-01', 'period_to' => '2006-03-30'],
    ['seq_no' => 2, 'employer_name' => 'ООО «ОЛМИ 2000»', 'sfr_reg_number' => '077-007-094213', 'period_from' => '2007-08-01', 'period_to' => '2008-10-31'],
    ['seq_no' => 3, 'employer_name' => 'ООО «АЙТИГРАФИКА»', 'sfr_reg_number' => '077-007-094927', 'period_from' => '2008-11-20', 'period_to' => '2009-04-22'],
    ['seq_no' => 4, 'employer_name' => 'ООО «ПРЕСТИЖ-МЕДИА»', 'sfr_reg_number' => '077-006-101584', 'period_from' => '2010-01-01', 'period_to' => '2010-01-31'],
    ['seq_no' => 5, 'employer_name' => 'ООО «АЙТИГРАФИКА»', 'sfr_reg_number' => '077-007-094927', 'period_from' => '2010-02-01', 'period_to' => '2010-06-16'],
    ['seq_no' => 6, 'employer_name' => 'ООО «СТ-ГРУПП»', 'sfr_reg_number' => '077-001-100191', 'period_from' => '2010-10-01', 'period_to' => '2011-07-08'],
    ['seq_no' => 7, 'employer_name' => 'ООО ИКБ «СОВКОМБАНК»', 'sfr_reg_number' => '054-026-034413', 'period_from' => '2011-07-19', 'period_to' => '2014-08-31'],
    ['seq_no' => 8, 'employer_name' => 'ПАО «СОВКОМБАНК»', 'sfr_reg_number' => '054-026-104728', 'period_from' => '2014-09-01', 'period_to' => '2015-05-15'],
    ['seq_no' => 9, 'employer_name' => 'ООО «Строительные конструкции и системы»', 'sfr_reg_number' => '077-007-094745', 'period_from' => '2015-09-21', 'period_to' => '2015-12-15'],
    ['seq_no' => 10, 'employer_name' => 'ООО «Керамика оптом»', 'sfr_reg_number' => '077-006-115058', 'period_from' => '2016-03-01', 'period_to' => '2016-03-31'],
    ['seq_no' => 11, 'employer_name' => 'ООО «ГЛОБАЛ»', 'sfr_reg_number' => '077-003-101628', 'period_from' => '2016-04-01', 'period_to' => '2016-09-30'],
    ['seq_no' => 12, 'employer_name' => 'ООО «ГЛОБАЛ»', 'sfr_reg_number' => '077-003-101628', 'period_from' => '2016-10-03', 'period_to' => '2017-04-10'],
    ['seq_no' => 13, 'employer_name' => 'ООО «Модные системы»', 'sfr_reg_number' => '077-009-118131', 'period_from' => '2017-04-11', 'period_to' => '2018-08-31'],
    ['seq_no' => 14, 'employer_name' => 'ООО «Стиль Трейд»', 'sfr_reg_number' => '077-009-118059', 'period_from' => '2018-09-01', 'period_to' => '2019-03-20'],
    ['seq_no' => 15, 'employer_name' => 'ООО «АСКОНА-ВЕК»', 'sfr_reg_number' => '043-580-013063', 'period_from' => '2019-03-21', 'period_to' => '2019-04-19'],
    ['seq_no' => 16, 'employer_name' => 'ООО «АКТИВ»', 'sfr_reg_number' => '077-005-116181', 'period_from' => '2019-04-22', 'period_to' => '2019-08-20'],
    ['seq_no' => 17, 'employer_name' => 'ООО «Международная группа компаний «Световые Технологии»', 'sfr_reg_number' => '087-309-064174', 'period_from' => '2019-10-17', 'period_to' => '2019-12-31'],
];

$result = $store->importExtract(
    $pdfPath,
    $bytes,
    $person,
    $std,
    $history,
);

echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
exit(!empty($result['ok']) ? 0 : 1);
