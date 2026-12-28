<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;

class Project extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'client',
        'description',
        'price',
        'status',
        'date_approved',
        'start_date',
        'deadline',
        'progress',
        'agent_id',
        'remarks',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'date_approved' => 'date',
            'start_date' => 'date',
            'deadline' => 'date',
            'progress' => 'integer',
        ];
    }

    protected $appends = ['size', 'duration', 'is_late'];

    public function agent()
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    public function histories()
    {
        return $this->hasMany(ProjectHistory::class)->latest('changed_at');
    }

    public function getSizeAttribute(): string
    {
        $price = (float) $this->price;

        if ($price < 100000) {
            return 'Small';
        }

        if ($price < 500000) {
            return 'Medium';
        }

        return 'Large';
    }

    public function getDurationAttribute(): ?int
    {
        if (!$this->start_date || !$this->deadline) {
            return null;
        }

        return $this->start_date->diffInDays($this->deadline) + 1;
    }

    public function getIsLateAttribute(): bool
    {
        return in_array($this->status, ['Approved', 'Ongoing'], true)
            && $this->deadline
            && $this->deadline->startOfDay()->lt(Carbon::today());
    }
}
