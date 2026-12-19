<?php

namespace App\Http\Requests;

use App\Models\FinanceFigure;

/** The town's own figure from this report year, opened by someone who may open the report. */
class FinanceCropRequest extends FinanceReportRequest
{
    public function authorize(): bool
    {
        $figure = $this->route('figure');

        return parent::authorize() && $figure instanceof FinanceFigure
            && $figure->municipality_id === $this->town()->id
            && $figure->document?->fiscal_year === $this->reportYear();
    }

    public function figure(): FinanceFigure
    {
        /** @var FinanceFigure */
        return $this->route('figure');
    }
}
