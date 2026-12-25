<?php

namespace App\Models;

use App\Services\WhatsAppCommunication;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WhatsAppTemplate extends Model
{
    public const MAX_NAME_LENGTH = 120;

    protected $table = 'whatsapp_templates';

    protected $fillable = [
        'name',
        'message',
        'is_active',
    ];

    protected $attributes = [
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $template): void {
            $name = $template->name;
            $name = is_string($name) ? trim($name) : $name;

            Validator::make(['name' => $name], [
                'name' => [
                    'required',
                    'string',
                    'max:'.self::MAX_NAME_LENGTH,
                    Rule::unique('whatsapp_templates', 'name')->ignore($template->getKey()),
                ],
            ])->validate();

            if ($error = WhatsAppCommunication::templateError($template->message)) {
                throw ValidationException::withMessages(['message' => $error]);
            }

            $template->name = $name;
        });
    }
}
