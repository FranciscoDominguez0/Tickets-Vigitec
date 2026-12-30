<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Http\Requests\Agent\AdministrarReferidosTicketRequest;
use App\Http\Requests\Agent\BloquearEmailTicketRequest;
use App\Http\Requests\Agent\CambiarPropietarioTicketRequest;
use App\Http\Requests\Agent\CrearRequisicionInventarioRequest;
use App\Http\Requests\Agent\EditarHorasSoporteTicketRequest;
use App\Http\Requests\Agent\GestionarColaboradorTicketRequest;
use App\Http\Requests\Agent\SolicitarRevisionEjecutivaRequest;
use App\Http\Requests\Agent\UnirTicketRequest;
use App\Http\Requests\Agent\VincularTicketRequest;
use App\Models\Ticket;
use App\Services\TicketOpcionesService;
use Closure;
use DomainException;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;

class TicketOpcionesController extends Controller
{
    public function __construct(
        protected TicketOpcionesService $servicioOpciones
    ) {}

    /**
     * Modifica el cliente titular o propietario del ticket.
     */
    public function cambiarPropietario(CambiarPropietarioTicketRequest $request, int $id): RedirectResponse
    {
        return $this->ejecutarAccion(
            $id,
            fn (Ticket $ticket, int $staffId) => $this->servicioOpciones->cambiarPropietario(
                $ticket,
                (int) $request->validated('user_id'),
                $staffId,
                $request->validated('motivo')
            ),
            'Propietario del ticket actualizado correctamente.'
        );
    }

    /**
     * Fusiona un ticket secundario dentro del ticket actual.
     */
    public function unir(UnirTicketRequest $request, int $id): RedirectResponse
    {
        return $this->ejecutarAccion(
            $id,
            fn (Ticket $ticket, int $staffId) => $this->servicioOpciones->unirTickets(
                $ticket,
                $request->validated('ticket_secundario_id'),
                $staffId,
                $request->validated('motivo')
            ),
            'Tickets fusionados correctamente.'
        );
    }

    /**
     * Vincula un ticket existente con el actual.
     */
    public function vincular(VincularTicketRequest $request, int $id): RedirectResponse
    {
        return $this->ejecutarAccion(
            $id,
            fn (Ticket $ticket, int $staffId) => $this->servicioOpciones->vincularTicket(
                $ticket,
                $request->validated('ticket_vinculado_id'),
                $staffId
            ),
            'Ticket vinculado exitosamente.'
        );
    }

    /**
     * Desvincula un ticket relacionado.
     */
    public function desvincular(int $id, int $linkId): RedirectResponse
    {
        return $this->ejecutarAccion(
            $id,
            fn (Ticket $ticket, int $staffId) => $this->servicioOpciones->desvincularTicket(
                $ticket,
                $linkId,
                $staffId
            ),
            'Vínculo eliminado exitosamente.'
        );
    }

    /**
     * Actualiza las horas de soporte registradas en el ticket.
     */
    public function actualizarHorasSoporte(EditarHorasSoporteTicketRequest $request, int $id): RedirectResponse
    {
        return $this->ejecutarAccion(
            $id,
            fn (Ticket $ticket, int $staffId) => $this->servicioOpciones->actualizarHorasSoporte(
                $ticket,
                $request->validated('support_start'),
                $request->validated('support_end'),
                $staffId
            ),
            'Horas de soporte guardadas con éxito.'
        );
    }

    /**
     * Añade una referencia a personal o departamento.
     */
    public function agregarReferido(AdministrarReferidosTicketRequest $request, int $id): RedirectResponse
    {
        return $this->ejecutarAccion(
            $id,
            fn (Ticket $ticket, int $staffId) => $this->servicioOpciones->agregarReferido(
                $ticket,
                $request->validated('staff_id') ? (int) $request->validated('staff_id') : null,
                $request->validated('dept_id') ? (int) $request->validated('dept_id') : null,
                $staffId
            ),
            'Referencia registrada con éxito.'
        );
    }

    /**
     * Elimina una referencia asignada al ticket.
     */
    public function eliminarReferido(int $id, int $referId): RedirectResponse
    {
        return $this->ejecutarAccion(
            $id,
            fn (Ticket $ticket, int $staffId) => $this->servicioOpciones->eliminarReferido(
                $ticket,
                $referId,
                $staffId
            ),
            'Referencia eliminada correctamente.'
        );
    }

    /**
     * Genera una requisición de inventario con los artículos solicitados.
     */
    public function crearRequisicion(CrearRequisicionInventarioRequest $request, int $id): RedirectResponse
    {
        return $this->ejecutarAccion(
            $id,
            fn (Ticket $ticket, int $staffId) => $this->servicioOpciones->crearRequisicion(
                $ticket,
                $request->validated('items'),
                $staffId
            ),
            'Solicitud de inventario creada satisfactoriamente.'
        );
    }

    /**
     * Registra un nuevo colaborador en el ticket.
     */
    public function agregarColaborador(GestionarColaboradorTicketRequest $request, int $id): RedirectResponse
    {
        return $this->ejecutarAccion(
            $id,
            fn (Ticket $ticket, int $staffId) => $this->servicioOpciones->agregarColaborador(
                $ticket,
                $request->validated('email'),
                $request->validated('name'),
                $request->validated('user_id') ? (int) $request->validated('user_id') : null,
                $staffId
            ),
            'Colaborador agregado correctamente.'
        );
    }

    /**
     * Elimina a un colaborador del ticket.
     */
    public function eliminarColaborador(int $id, int $collaboratorId): RedirectResponse
    {
        return $this->ejecutarAccion(
            $id,
            fn (Ticket $ticket, int $staffId) => $this->servicioOpciones->eliminarColaborador(
                $ticket,
                $collaboratorId,
                $staffId
            ),
            'Colaborador removido exitosamente.'
        );
    }

    /**
     * Solicita una revisión ejecutiva para el ticket.
     */
    public function solicitarRevision(SolicitarRevisionEjecutivaRequest $request, int $id): RedirectResponse
    {
        return $this->ejecutarAccion(
            $id,
            fn (Ticket $ticket, int $staffId) => $this->servicioOpciones->solicitarRevisionEjecutiva(
                $ticket,
                (int) $request->validated('manager_id'),
                $request->validated('motivo'),
                $staffId
            ),
            'Revisión ejecutiva solicitada con éxito.'
        );
    }

    /**
     * Bloquea el correo electrónico o dominio del cliente del ticket.
     */
    public function bloquearEmail(BloquearEmailTicketRequest $request, int $id): RedirectResponse
    {
        return $this->ejecutarAccion(
            $id,
            fn (Ticket $ticket, int $staffId) => $this->servicioOpciones->bloquearEmail(
                $ticket,
                $staffId,
                $request->validated('motivo'),
                $request->boolean('bloquear_dominio')
            ),
            'Correo electrónico bloqueado exitosamente.'
        );
    }

    /**
     * Ejecuta una operación de opciones de ticket con control uniforme de errores de dominio.
     */
    private function ejecutarAccion(int $ticketId, Closure $operacion, string $mensajeExito): RedirectResponse
    {
        $agente = auth('staff')->user();
        $staffId = (int) ($agente?->id ?? 1);
        $ticket = Ticket::findOrFail($ticketId);

        if ($agente?->empresa_id && (int) $ticket->empresa_id !== (int) $agente->empresa_id) {
            abort(403, 'No tiene permisos para modificar este ticket.');
        }

        try {
            $operacion($ticket, $staffId);

            return back()->with('success', $mensajeExito);
        } catch (DomainException|InvalidArgumentException $excepcion) {
            return back()->with('error', $excepcion->getMessage());
        }
    }
}
