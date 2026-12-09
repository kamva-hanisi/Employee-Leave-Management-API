<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LeaveType extends Model
{
    use HasFactory;

    protected $attributes = ['active' => true];

    protected $fillable = [
        'name',
        'annual_days',
        'active',
    ];

    protected $casts = ['annual_days' => 'integer', 'active' => 'boolean'];

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }
}
