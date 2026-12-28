<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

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
            'date_approved' => 'date:Y-m-d',
            'start_date' => 'date:Y-m-d',
            'deadline' => 'date:Y-m-d',
            'progress' => 'integer',
        ];
    }

    protected $appends = ['size', 'duration', 'is_late', 'days_late'];

    public function agent()
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    public function histories()
    {
        return $this->hasMany(ProjectHistory::class)->latest('changed_at');
    }

    public function scopeInReportDateRange(Builder $query, ?string $from, ?string $to): Builder
    {
        if (! $from && ! $to) {
            return $query;
        }

        return $query->where(function (Builder $dates) use ($from, $to) {
            $dates->where(function (Builder $approved) use ($from, $to) {
                $approved->whereNotNull('date_approved')
                    ->when($from, fn (Builder $q) => $q->whereDate('date_approved', '>=', $from))
                    ->when($to, fn (Builder $q) => $q->whereDate('date_approved', '<=', $to));
            })->orWhere(function (Builder $unapproved) use ($from, $to) {
                $unapproved->whereNull('date_approved')
                    ->when($from, fn (Builder $q) => $q->whereDate('created_at', '>=', $from))
                    ->when($to, fn (Builder $q) => $q->whereDate('created_at', '<=', $to));
            });
        });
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
        if (! $this->start_date || ! $this->deadline) {
            return null;
        }

        return $this->start_date->diffInDays($this->deadline) + 1;
    }

    public function getIsLateAttribute(): bool
    {
        return in_array($this->status, ['Approved', 'Ongoing'], true)
            && $this->deadline
            && Carbon::parse($this->deadline)->startOfDay()->lt(Carbon::today());
    }

    public function getDaysLateAttribute(): int
    {
        if (! $this->is_late) {
            return 0;
        }

        return (int) Carbon::parse($this->deadline)->startOfDay()->diffInDays(Carbon::today());
    }
}
