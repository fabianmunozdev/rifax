<?php

namespace App\Filament\Support;

use Filament\Support\Contracts\HasLabel;

/**
 * Grupos del menú lateral, en el orden en que aparecen: primero lo que se
 * atiende a diario (conversaciones y pagos), al final la configuración.
 */
enum AdminNavigationGroup: string implements HasLabel
{
    case Attention = 'attention';
    case Sales = 'sales';
    case Reports = 'reports';
    case WhatsApp = 'whatsapp';
    case Configuration = 'configuration';
    case AccessControl = 'access_control';

    public function getLabel(): string
    {
        return __('admin.navigation.groups.'.$this->value);
    }
}
