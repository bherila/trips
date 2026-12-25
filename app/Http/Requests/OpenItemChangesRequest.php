<?php

namespace App\Http\Requests;

use App\Domain\Trips\OpenItems;
use App\Models\OpenItem;
use Illuminate\Support\Arr;

/** Some of an item's details. What is left out stays as it is. */
final class OpenItemChangesRequest extends OpenItemRequest
{
    protected function prepareForValidation(): void
    {
        $item = $this->route('item');
        if ($item instanceof OpenItem) {
            $this->mergeIfMissing(Arr::except(OpenItems::present($item), 'id'));
        }
    }
}
