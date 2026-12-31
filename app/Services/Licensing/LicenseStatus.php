<?php

namespace App\Services\Licensing;

enum LicenseStatus: string
{
    case Valid = 'valid';
    case Missing = 'missing';
    case Invalid = 'invalid';
    case Untrusted = 'untrusted';
    case Unsupported = 'unsupported';
    case ConfigurationError = 'configuration_error';
    case StorageError = 'storage_error';
    case DomainMismatch = 'domain_mismatch';
    case InstallationMismatch = 'installation_mismatch';
    case NotYetValid = 'not_yet_valid';
    case Expired = 'expired';
    case ClockRollback = 'clock_rollback';

    public function label(): string
    {
        return match ($this) {
            self::Valid => 'Licencia válida',
            self::Missing => 'Sin licencia activada',
            self::Invalid => 'Licencia o firma no válida',
            self::Untrusted => 'Emisor de licencia no reconocido',
            self::Unsupported => 'PHP Sodium no disponible',
            self::ConfigurationError => 'Configuración de licencias no válida',
            self::StorageError => 'Almacenamiento de licencias no disponible o dañado',
            self::DomainMismatch => 'Licencia o acceso correspondiente a otro dominio',
            self::InstallationMismatch => 'Licencia correspondiente a otra instalación',
            self::NotYetValid => 'La licencia aún no es válida; compruebe el reloj',
            self::Expired => 'Licencia caducada',
            self::ClockRollback => 'Retroceso del reloj detectado; revise la fecha del sistema',
        };
    }
}
