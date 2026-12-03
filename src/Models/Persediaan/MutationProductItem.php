<?php

namespace Icso\Accounting\Models\Persediaan;

use Illuminate\Database\Eloquent\Model;

class MutationProductItem extends Model
{
    protected $table = 'als_warehouse_mutation_product_items';
    protected $guarded = [];
    public $timestamps = false;
}
