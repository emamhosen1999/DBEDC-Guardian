<?php

namespace App\Models\HRM;

use App\Models\User;
use Database\Factories\AttendanceTypeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AttendanceType extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'description',
        'icon',
        'config',
        'is_active',
        'priority',
        'required_permissions',
    ];

    protected $casts = [
        'config' => 'array',
        'required_permissions' => 'array',
        'is_active' => 'boolean',
    ];

    /**
     * Create a new factory instance for the model.
     */
    protected static function newFactory(): AttendanceTypeFactory
    {
        return AttendanceTypeFactory::new();
    }

    public function users()
    {
        return $this->hasMany(User::class, 'attendance_type_id');
    }

    public function biometricDevices()
    {
        return $this->belongsToMany(
            BiometricDevice::class,
            'attendance_type_biometric_device',
            'attendance_type_id',
            'biometric_device_id'
        )->withPivot('created_at');
    }

    // Scope for active attendance types
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function requiresLocation(): bool
    {
        $baseSlug = preg_replace('/_\d+$/', '', (string) $this->slug);
        $config = $this->config ?? [];

        if (in_array($baseSlug, ['geo_polygon', 'route_waypoint'], true)) {
            return ! (bool) ($config['allow_without_location'] ?? false);
        }

        if ($baseSlug === 'qr_code') {
            $qrCodes = is_array($config['qr_codes'] ?? null) ? $config['qr_codes'] : [];
            $activeQrCode = collect($qrCodes)
                ->first(fn ($item) => is_array($item) && ($item['is_active'] ?? true) !== false)
                ?? [];

            return (bool) ($config['require_location'] ?? false)
                || (bool) ($activeQrCode['require_location'] ?? false);
        }

        return false;
    }
}
