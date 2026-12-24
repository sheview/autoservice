<?php

namespace App\Modules\Platform\Support;

use Maatwebsite\Excel\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

/**
 * Text people typed goes into an Excel cell as text: "=..." is no formula, and "+66812345678" or
 * the serial "12E5" no number. Plain numbers stay numbers, to add up.
 */
class SafeValueBinder extends DefaultValueBinder
{
    public function bindValue(Cell $cell, mixed $value): bool
    {
        if (is_string($value) && $value !== '' && preg_match('/^-?(0|[1-9]\d{0,14})(\.\d+)?$/D', $value) !== 1) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }
}
