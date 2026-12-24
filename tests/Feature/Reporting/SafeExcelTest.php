<?php

use App\Modules\Reporting\Exports\ReportSheet;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

it('writes what people typed as text, never as a formula or a changed number', function () {
    $path = tempnam(sys_get_temp_dir(), 'xls');
    file_put_contents($path, Excel::raw(new ReportSheet('T', ['a'], [[
        '=HYPERLINK("http://x.example","y")', '=1+1', '+66812345678', '12E5', '0812345678', 150, '1500.50', '-5', null,
    ]]), Maatwebsite\Excel\Excel::XLSX));
    $sheet = IOFactory::load($path)->getActiveSheet();
    unlink($path);

    foreach (['A' => '=HYPERLINK("http://x.example","y")', 'B' => '=1+1', 'C' => '+66812345678', 'D' => '12E5', 'E' => '0812345678'] as $column => $text) {
        expect($sheet->getCell($column.'2')->getDataType())->toBe(DataType::TYPE_STRING)
            ->and((string) $sheet->getCell($column.'2')->getValue())->toBe($text);
    }
    foreach (['F' => 150, 'G' => 1500.5, 'H' => -5] as $column => $number) {
        expect($sheet->getCell($column.'2')->getDataType())->toBe(DataType::TYPE_NUMERIC)
            ->and($sheet->getCell($column.'2')->getValue())->toEqual($number);
    }
});
