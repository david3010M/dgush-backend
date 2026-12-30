<?php

namespace App\Http\Requests;

use App\Models\CulquiLog;
use Illuminate\Validation\Rule;

class IndexCulquiLogRequest extends IndexRequest
{
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'action' => ['nullable', Rule::in(array_keys(CulquiLog::ACTIONS))],
            'only_errors' => ['nullable', 'in:true,false'],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ];
    }
}
