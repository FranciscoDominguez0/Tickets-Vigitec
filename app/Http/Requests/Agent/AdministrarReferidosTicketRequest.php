<?php

namespace App\Http\Requests\Agent;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class AdministrarReferidosTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth('staff')->check();
    }

    /**
     * Reglas de validación para asignar un referido al ticket.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'staff_id' => ['nullable', 'integer', 'exists:staff,id'],
            'dept_id' => ['nullable', 'integer', 'exists:departments,id'],
        ];
    }

    /**
     * Validaciones cruzadas posteriores a las reglas base.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validador): void {
                if (empty($this->staff_id) && empty($this->dept_id)) {
                    $validador->errors()->add('referido', 'Debe seleccionar un agente o un departamento para referir el ticket.');
                }
            },
        ];
    }

    /**
     * Mensajes de validación personalizados.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'staff_id.exists' => 'El agente seleccionado no existe.',
            'dept_id.exists' => 'El departamento seleccionado no existe.',
        ];
    }
}
