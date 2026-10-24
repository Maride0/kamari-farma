<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    public const ROLE_ADMIN = 'admin';

    public const ROLE_KASIR = 'kasir';

    public const ROLE_DOKTER = 'dokter';

    public const ROLE_APOTEKER = 'apoteker';

    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'username',
        'role',
        'status',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    protected static function booted(): void
    {
        // User cascades bypass child model events, so validate both role profiles here.
        static::deleting(fn (User $user) => $user->assertUnreferenced());
    }

    public function assertUnreferenced(): void
    {
        $this->dokter()->first()?->assertUnreferenced();

        if ($this->kasir?->transaksiPenjualans()->exists()
            || DoctorFeeSettlement::where('created_by', $this->id)->exists()
            || CoaOpeningBalance::where('created_by', $this->id)->orWhere('updated_by', $this->id)->exists()
            || PrescriptionPickupQueue::where('preparing_by', $this->id)
                ->orWhere('completed_by', $this->id)->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'user' => 'Pengguna memiliki riwayat operasional atau akuntansi dan tidak dapat dihapus. Nonaktifkan pengguna jika aksesnya harus dihentikan.',
            ]);
        }
    }

    public function dokter(): HasOne
    {
        return $this->hasOne(Dokter::class, 'user_id', 'id');
    }

    public function kasir(): HasOne
    {
        return $this->hasOne(Kasir::class, 'user_id', 'id');
    }
}
