<?php

namespace Tests\Arch\fixtures\audit\Modules\Trade\Services;

use Illuminate\Database\Eloquent\Model;

/** A model outside a Models folder is still a model to audit. */
class Draft extends Model {}
