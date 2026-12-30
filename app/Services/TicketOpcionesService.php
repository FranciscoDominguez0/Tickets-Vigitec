<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Banlist;
use App\Models\Department;
use App\Models\Requisition;
use App\Models\RequisitionItem;
use App\Models\Staff;
use App\Models\Thread;
use App\Models\ThreadEntry;
use App\Models\Ticket;
use App\Models\TicketApproval;
use App\Models\TicketCollaborator;
use App\Models\TicketLink;
use App\Models\TicketReferral;
use App\Models\TicketStatus;
use App\Models\User;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class TicketOpcionesService
{
    /**
     * Prepara todas las colecciones y parámetros requeridos por los modales de opciones del ticket.
     *
     * @return array{
     *     usuarios: Collection<int, User>,
     *     gerentes: Collection<int, Staff>,
     *     vinculosTicket: Collection<int, TicketLink>,
     *     maxColaboradores: int
     * }
     */
    public function obtenerDatosParaVista(Ticket $ticket, ?Collection $personalActivo = null): array
    {
        $empresaId = (int) ($ticket->empresa_id ?? 1);

        $ticket->loadMissing([
            'vinculos.ticketVinculado.status',
            'vinculosEntrantes.ticket.status',
            'referidos.staff',
            'referidos.departamento',
            'aprobaciones.solicitante',
            'aprobaciones.gerente',
            'requisiciones.items',
            'requisiciones.agente',
            'colaboradores',
        ]);

        $usuarios = User::where('empresa_id', $empresaId)
            ->where('status', 1)
            ->orderBy('firstname')
            ->get();

        $gerentes = $personalActivo
            ? $personalActivo->where('empresa_id', $empresaId)->values()
            : Staff::where('empresa_id', $empresaId)->where('is_active', 1)->orderBy('firstname')->get();

        $vinculosTicket = $ticket->vinculos
            ->concat($ticket->vinculosEntrantes)
            ->unique('id')
            ->values();

        $maxColaboradores = (int) AppSetting::obtener('users.max_collaborators_per_ticket', 10, $empresaId);

        return [
            'usuarios' => $usuarios,
            'gerentes' => $gerentes,
            'vinculosTicket' => $vinculosTicket,
            'maxColaboradores' => $maxColaboradores,
        ];
    }

    /**
     * Registra una nota interna de auditoría dentro del hilo de un ticket.
     */
    public function registrarNotaInterna(Ticket $ticket, string $contenido, int $staffId): ThreadEntry
    {
        $hilo = $this->obtenerOCrearHilo($ticket);

        $entrada = $hilo->entries()->create([
            'empresa_id' => $ticket->empresa_id,
            'staff_id' => $staffId,
            'body' => $contenido,
            'is_internal' => 1,
            'created' => now(),
            'updated' => now(),
        ]);

        $ticket->update(['updated' => now()]);

        return $entrada;
    }

    /**
     * Cambia el usuario propietario de un ticket.
     */
    public function cambiarPropietario(Ticket $ticket, int $nuevoUsuarioId, int $staffId, ?string $motivo = null): Ticket
    {
        $nuevoUsuario = User::where('empresa_id', $ticket->empresa_id)->find($nuevoUsuarioId);

        if (! $nuevoUsuario) {
            throw new DomainException('El cliente seleccionado no pertenece a esta empresa o no existe.');
        }

        if ((int) $ticket->user_id === $nuevoUsuario->id) {
            throw new DomainException('El cliente seleccionado ya es el propietario actual del ticket.');
        }

        $nombreAnterior = $ticket->user?->name ?? 'Sin asignar';

        $ticket->user_id = $nuevoUsuario->id;
        $ticket->save();

        $mensaje = $this->agregarMotivo(
            "Propietario del ticket cambiado de \"{$nombreAnterior}\" a \"{$nuevoUsuario->name}\".",
            $motivo
        );

        $this->registrarNotaInterna($ticket, $mensaje, $staffId);

        return $ticket;
    }

    /**
     * Fusiona un ticket secundario dentro del ticket principal actual.
     */
    public function unirTickets(Ticket $ticketPrincipal, string|int $ticketSecundarioIdentificador, int $staffId, ?string $motivo = null): Ticket
    {
        $ticketSecundario = $this->buscarTicketRelacionado(
            $ticketPrincipal,
            $ticketSecundarioIdentificador,
            'El ticket secundario a fusionar no fue encontrado en esta empresa.',
            'No es posible fusionar un ticket consigo mismo.'
        );

        DB::transaction(function () use ($ticketPrincipal, $ticketSecundario, $staffId, $motivo): void {
            TicketLink::firstOrCreate([
                'ticket_id' => $ticketPrincipal->id,
                'linked_ticket_id' => $ticketSecundario->id,
            ], [
                'empresa_id' => $ticketPrincipal->empresa_id,
                'created' => now(),
            ]);

            $idCerrado = (int) (TicketStatus::where('name', 'Cerrado')->value('id') ?? 5);

            $ticketSecundario->status_id = $idCerrado;
            $ticketSecundario->closed = $ticketSecundario->closed ?? now();
            $ticketSecundario->closed_at = $ticketSecundario->closed_at ?? now();
            $ticketSecundario->save();

            $mensajeSecundario = $this->agregarMotivo(
                "Este ticket fue fusionado en el ticket #{$ticketPrincipal->ticket_number}.",
                $motivo
            );
            $this->registrarNotaInterna($ticketSecundario, $mensajeSecundario, $staffId);

            $mensajePrincipal = $this->agregarMotivo(
                "El ticket #{$ticketSecundario->ticket_number} fue fusionado dentro de este ticket.",
                $motivo
            );
            $this->registrarNotaInterna($ticketPrincipal, $mensajePrincipal, $staffId);
        });

        return $ticketPrincipal;
    }

    /**
     * Vincula un ticket relacionado con el ticket actual.
     */
    public function vincularTicket(Ticket $ticket, string|int $ticketIdentificador, int $staffId): TicketLink
    {
        $ticketAVincular = $this->buscarTicketRelacionado(
            $ticket,
            $ticketIdentificador,
            'El ticket a vincular no fue encontrado.',
            'No se puede vincular un ticket consigo mismo.'
        );

        $vinculoExistente = TicketLink::where(function ($consulta) use ($ticket, $ticketAVincular): void {
            $consulta->where('ticket_id', $ticket->id)->where('linked_ticket_id', $ticketAVincular->id);
        })->orWhere(function ($consulta) use ($ticket, $ticketAVincular): void {
            $consulta->where('ticket_id', $ticketAVincular->id)->where('linked_ticket_id', $ticket->id);
        })->exists();

        if ($vinculoExistente) {
            throw new DomainException('Estos tickets ya se encuentran vinculados.');
        }

        $vinculo = TicketLink::create([
            'ticket_id' => $ticket->id,
            'linked_ticket_id' => $ticketAVincular->id,
            'empresa_id' => $ticket->empresa_id,
            'created' => now(),
        ]);

        $this->registrarNotaInterna($ticket, "Ticket #{$ticketAVincular->ticket_number} vinculado a este ticket.", $staffId);

        return $vinculo;
    }

    /**
     * Elimina el vínculo entre dos tickets.
     */
    public function desvincularTicket(Ticket $ticket, int $enlaceId, int $staffId): void
    {
        $vinculo = TicketLink::where('id', $enlaceId)
            ->where(function ($consulta) use ($ticket): void {
                $consulta->where('ticket_id', $ticket->id)
                    ->orWhere('linked_ticket_id', $ticket->id);
            })->firstOrFail();

        $otroTicket = $vinculo->obtenerTicketRelacionado($ticket->id);
        $numeroOtro = $otroTicket ? $otroTicket->ticket_number : (string) $vinculo->obtenerTicketRelacionadoId($ticket->id);

        $vinculo->delete();

        $this->registrarNotaInterna($ticket, "Vínculo con el ticket #{$numeroOtro} eliminado.", $staffId);
    }

    /**
     * Modifica las horas de soporte registradas para el ticket.
     */
    public function actualizarHorasSoporte(Ticket $ticket, ?string $inicio, ?string $fin, int $staffId): Ticket
    {
        $ticket->support_start = ! empty($inicio) ? Carbon::parse($inicio) : null;
        $ticket->support_end = ! empty($fin) ? Carbon::parse($fin) : null;
        $ticket->save();

        $textoInicio = $ticket->support_start ? $ticket->support_start->format('d/m/Y H:i') : 'Sin definir';
        $textoFin = $ticket->support_end ? $ticket->support_end->format('d/m/Y H:i') : 'Sin definir';

        $this->registrarNotaInterna(
            $ticket,
            "Horas de soporte actualizadas: Inicio: {$textoInicio} | Fin: {$textoFin}.",
            $staffId
        );

        return $ticket;
    }

    /**
     * Añade una referencia de departamento o personal al ticket.
     */
    public function agregarReferido(Ticket $ticket, ?int $staffIdReferido, ?int $deptIdReferido, int $staffId): TicketReferral
    {
        $partesDestino = [];

        if ($staffIdReferido) {
            $agente = Staff::where('empresa_id', $ticket->empresa_id)->find($staffIdReferido);
            if (! $agente) {
                throw new DomainException('El agente seleccionado no pertenece a esta empresa.');
            }
            $partesDestino[] = "Agente {$agente->nombreCompleto()}";
        }

        if ($deptIdReferido) {
            $departamento = Department::where('empresa_id', $ticket->empresa_id)->find($deptIdReferido);
            if (! $departamento) {
                throw new DomainException('El departamento seleccionado no pertenece a esta empresa.');
            }
            $partesDestino[] = "Departamento {$departamento->name}";
        }

        $referenciaExistente = TicketReferral::where('ticket_id', $ticket->id)
            ->where('staff_id', $staffIdReferido)
            ->where('dept_id', $deptIdReferido)
            ->exists();

        if ($referenciaExistente) {
            throw new DomainException('Este ticket ya se encuentra referido al destino seleccionado.');
        }

        $referido = TicketReferral::create([
            'ticket_id' => $ticket->id,
            'staff_id' => $staffIdReferido,
            'dept_id' => $deptIdReferido,
            'created' => now(),
        ]);

        $destinatario = $partesDestino !== [] ? implode(' / ', $partesDestino) : 'desconocido';
        $this->registrarNotaInterna($ticket, "Ticket referido a: {$destinatario}.", $staffId);

        return $referido;
    }

    /**
     * Elimina una referencia del ticket.
     */
    public function eliminarReferido(Ticket $ticket, int $referidoId, int $staffId): void
    {
        $referido = TicketReferral::where('id', $referidoId)
            ->where('ticket_id', $ticket->id)
            ->firstOrFail();

        $referido->delete();

        $this->registrarNotaInterna($ticket, 'Se eliminó una referencia asignada al ticket.', $staffId);
    }

    /**
     * Genera una nueva solicitud de requisición de inventario con sus artículos.
     *
     * @param  array<int, array{product_name: string, quantity: int|string}>  $items
     */
    public function crearRequisicion(Ticket $ticket, array $items, int $staffId): Requisition
    {
        return DB::transaction(function () use ($ticket, $items, $staffId): Requisition {
            $nombreCliente = $ticket->user?->name ?? ($ticket->walkin_phone ?? 'Cliente');

            $requisicion = Requisition::create([
                'ticket_id' => $ticket->id,
                'empresa_id' => $ticket->empresa_id,
                'agent_id' => $staffId,
                'client_id' => $ticket->user_id,
                'client_name' => $nombreCliente,
                'status' => 'pending',
                'created_at' => now(),
            ]);

            $cantidadArticulos = 0;

            foreach ($items as $item) {
                $nombreProducto = trim((string) ($item['product_name'] ?? ''));
                $cantidad = (int) ($item['quantity'] ?? 0);

                if ($nombreProducto !== '' && $cantidad > 0) {
                    RequisitionItem::create([
                        'requisition_id' => $requisicion->id,
                        'product_name' => $nombreProducto,
                        'quantity' => $cantidad,
                        'quantity_used' => 0,
                    ]);
                    $cantidadArticulos++;
                }
            }

            $this->registrarNotaInterna(
                $ticket,
                "Solicitud de requisición de inventario #{$requisicion->id} registrada ({$cantidadArticulos} artículos solicitados).",
                $staffId
            );

            return $requisicion;
        });
    }

    /**
     * Añade un colaborador al ticket verificando los límites configurados.
     */
    public function agregarColaborador(Ticket $ticket, string $email, ?string $nombre, ?int $usuarioId, int $staffId): TicketCollaborator
    {
        $limiteMaximo = (int) AppSetting::obtener('users.max_collaborators_per_ticket', 10, $ticket->empresa_id);

        if ($ticket->colaboradores()->count() >= $limiteMaximo) {
            throw new DomainException("Se ha alcanzado el límite máximo permitido de {$limiteMaximo} colaboradores para este ticket.");
        }

        $emailLimpio = Str::lower(trim($email));

        $colaboradorExistente = TicketCollaborator::where('ticket_id', $ticket->id)
            ->where('email', $emailLimpio)
            ->exists();

        if ($colaboradorExistente) {
            throw new DomainException('Este correo ya está registrado como colaborador en el ticket.');
        }

        if (! $usuarioId) {
            $usuarioEncontrado = User::where('empresa_id', $ticket->empresa_id)
                ->where('email', $emailLimpio)
                ->first();

            if ($usuarioEncontrado) {
                $usuarioId = $usuarioEncontrado->id;
                $nombre = $nombre ?: $usuarioEncontrado->name;
            }
        }

        $colaborador = TicketCollaborator::create([
            'ticket_id' => $ticket->id,
            'empresa_id' => $ticket->empresa_id,
            'user_id' => $usuarioId,
            'name' => $nombre ?: $emailLimpio,
            'email' => $emailLimpio,
            'role' => 'colaborador',
        ]);

        $nombreMostrar = $colaborador->name ?: $emailLimpio;
        $this->registrarNotaInterna($ticket, "Colaborador agregado: {$nombreMostrar} ({$emailLimpio}).", $staffId);

        return $colaborador;
    }

    /**
     * Elimina un colaborador asignado al ticket.
     */
    public function eliminarColaborador(Ticket $ticket, int $colaboradorId, int $staffId): void
    {
        $colaborador = TicketCollaborator::where('id', $colaboradorId)
            ->where('ticket_id', $ticket->id)
            ->firstOrFail();

        $nombreMostrar = $colaborador->name ?: $colaborador->email;
        $colaborador->delete();

        $this->registrarNotaInterna($ticket, "Colaborador removido: {$nombreMostrar}.", $staffId);
    }

    /**
     * Crea una solicitud de revisión ejecutiva asignada a un gerente o supervisor.
     */
    public function solicitarRevisionEjecutiva(Ticket $ticket, int $gerenteId, string $motivo, int $staffId): TicketApproval
    {
        $gerente = Staff::where('empresa_id', $ticket->empresa_id)->find($gerenteId);

        if (! $gerente) {
            throw new DomainException('El gerente seleccionado no pertenece a esta empresa o no existe.');
        }

        $aprobacion = TicketApproval::create([
            'ticket_id' => $ticket->id,
            'requested_by_staff_id' => $staffId,
            'manager_id' => $gerente->id,
            'status' => 'pending',
            'created_at' => now(),
        ]);

        $this->registrarNotaInterna(
            $ticket,
            "Revisión ejecutiva solicitada a {$gerente->nombreCompleto()}. Motivo: {$motivo}",
            $staffId
        );

        return $aprobacion;
    }

    /**
     * Bloquea el correo electrónico o dominio del cliente del ticket en la lista negra.
     */
    public function bloquearEmail(Ticket $ticket, int $staffId, ?string $motivo = null, bool $bloquearDominio = false): Banlist
    {
        $correo = $ticket->user?->email;

        if (empty($correo) || ! str_contains($correo, '@')) {
            throw new InvalidArgumentException('El ticket no cuenta con un correo electrónico válido asociado para bloquear.');
        }

        $correo = Str::lower(trim($correo));
        $dominio = Str::after($correo, '@');

        $existente = Banlist::where('empresa_id', $ticket->empresa_id)
            ->where(function ($consulta) use ($correo, $dominio, $bloquearDominio): void {
                if ($bloquearDominio) {
                    $consulta->where('domain', $dominio);
                } else {
                    $consulta->where('email', $correo);
                }
            })->first();

        $nota = $motivo ?: "Bloqueado desde opciones del ticket #{$ticket->ticket_number}";

        if ($existente) {
            if ($existente->is_active) {
                throw new DomainException('El destinatario o dominio ya se encuentra en la lista de bloqueo.');
            }

            $existente->update([
                'is_active' => true,
                'notes' => $nota,
                'updated' => now(),
            ]);

            $bloqueo = $existente;
        } else {
            $bloqueo = Banlist::create([
                'empresa_id' => $ticket->empresa_id,
                'email' => $bloquearDominio ? null : $correo,
                'domain' => $bloquearDominio ? $dominio : null,
                'notes' => $nota,
                'is_active' => true,
                'created' => now(),
                'updated' => now(),
            ]);
        }

        $identificador = $bloquearDominio ? "@{$dominio}" : $correo;
        $this->registrarNotaInterna(
            $ticket,
            "El identificador {$identificador} fue ingresado a la lista de bloqueo.",
            $staffId
        );

        return $bloqueo;
    }

    /**
     * Busca un ticket relacionado dentro de la misma empresa por ID o número de ticket.
     */
    private function buscarTicketRelacionado(
        Ticket $ticketBase,
        string|int $identificador,
        string $mensajeNoEncontrado,
        string $mensajeMismoTicket
    ): Ticket {
        $identificadorLimpio = ltrim(trim((string) $identificador), '#');

        if ($identificadorLimpio === '') {
            throw new InvalidArgumentException($mensajeNoEncontrado);
        }

        $ticketObjetivo = Ticket::where('empresa_id', $ticketBase->empresa_id)
            ->where(function ($consulta) use ($identificadorLimpio): void {
                $consulta->where('ticket_number', $identificadorLimpio);

                if (ctype_digit($identificadorLimpio)) {
                    $consulta->orWhere('id', (int) $identificadorLimpio);
                }
            })->first();

        if (! $ticketObjetivo) {
            throw new InvalidArgumentException($mensajeNoEncontrado);
        }

        if ($ticketObjetivo->id === $ticketBase->id) {
            throw new InvalidArgumentException($mensajeMismoTicket);
        }

        return $ticketObjetivo;
    }

    /**
     * Obtiene el hilo existente del ticket o crea uno nuevo si aún no existe.
     */
    private function obtenerOCrearHilo(Ticket $ticket): Thread
    {
        if ($ticket->thread) {
            return $ticket->thread;
        }

        return Thread::create([
            'ticket_id' => $ticket->id,
            'empresa_id' => $ticket->empresa_id,
            'created' => now(),
        ]);
    }

    /**
     * Anexa el motivo al texto de auditoría si se proporcionó alguno.
     */
    private function agregarMotivo(string $mensajeBase, ?string $motivo): string
    {
        $motivoLimpio = trim((string) $motivo);

        if ($motivoLimpio === '') {
            return $mensajeBase;
        }

        return "{$mensajeBase} Motivo: {$motivoLimpio}";
    }
}
