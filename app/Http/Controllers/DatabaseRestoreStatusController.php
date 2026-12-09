<?php

namespace App\Http\Controllers;

use App\Services\WebDatabaseRestore;
use Illuminate\Http\Request;

/** Called by the first global middleware, before sessions, maintenance or DB-backed authentication. */
final class DatabaseRestoreStatusController
{
    public function __invoke(Request $request)
    {
        $headers = [
            'Cache-Control' => 'private, no-store, max-age=0',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Content-Security-Policy' => "default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'",
        ];
        if (! $request->isMethod('GET')) {
            return response('', 405, $headers);
        }
        $token = $request->header('X-Asovec-Status');
        if ($token !== null) {
            $status = is_string($token) ? WebDatabaseRestore::status($token) : null;

            return response()->json($status ?? ['error' => 'Estado no disponible.'], $status === null ? 404 : 200, $headers);
        }

        return response(<<<'HTML'
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Asovec · Restauración</title>
<style>
[hidden]{display:none!important}:root{color-scheme:light dark;font-family:system-ui,sans-serif;background:#f5f5f5;color:#18181b}body{margin:0;padding:24px}main{max-width:680px;margin:6vh auto;background:white;border:1px solid #d4d4d8;border-radius:12px;padding:24px}h1{font-size:1.5rem}h2{font-size:1.1rem}p{line-height:1.55}.muted{color:#52525b;font-size:.9rem}.notice{border-left:4px solid #d97706;padding:10px 14px;background:#fef3c7;color:#78350f}a{color:#0369a1}@media(prefers-color-scheme:dark){:root{background:#18181b;color:#f4f4f5}main{background:#27272a;border-color:#52525b}.muted{color:#a1a1aa}a{color:#7dd3fc}.notice{background:#422006;color:#fde68a}}
</style></head><body><main><h1>Restauración de Asovec</h1><h2 id="phase" role="status" aria-live="polite">Consultando estado…</h2><p id="detail">Puede consultar el resultado en esta página. Si se trata de una importación directa, mantenga abierta también la pestaña que inició la operación.</p><progress id="activity" style="width:100%" aria-label="Actividad de restauración"></progress><p id="prior" hidden></p><p id="updated" class="muted"></p><p id="warning" class="notice" hidden></p><p id="return" hidden><a href="../../admin">Volver a Asovec e iniciar sesión</a></p><p class="muted">Esta página solo permite consultar el progreso. No comparta su dirección: incluye una clave temporal de consulta. Si la restauración se interrumpe, no fuerce la salida del mantenimiento.</p></main>
<script>
'use strict';
const token=location.hash.slice(1),phase=document.getElementById('phase'),detail=document.getElementById('detail'),updated=document.getElementById('updated'),warning=document.getElementById('warning'),back=document.getElementById('return'),activity=document.getElementById('activity'),prior=document.getElementById('prior');
const labels={queued:['Preparando la restauración','Esperando a que terminen las peticiones activas y se inicie el proceso independiente.'],checking:['Verificando copia y destino','Comprobando autenticidad, SHA-256, versión, estructura y conexión SQL.'],maintenance:['Activando mantenimiento','Se está cerrando el acceso normal a la aplicación.'],backing_up:['Creando copia preventiva','Se guarda el estado actual antes de modificar los datos.'],importing:['Restaurando base de datos','Importando los datos de la copia autenticada.'],recovering:['Recuperando copia preventiva','La importación ha fallado. Se está intentando recuperar el estado anterior.'],verifying:['Comprobaciones finales','Verificando el estado e invalidando las sesiones antiguas.'],restored:['Restauración completada','La comprobación de estructura ha terminado y se ha levantado el mantenimiento. Inicie sesión de nuevo y compruebe los datos.'],rolled_back:['Restauración fallida; copia preventiva recuperada','Se recuperó el estado previo y se ha levantado el mantenimiento. Compruebe los datos antes de realizar otras operaciones.'],failed:['No se inició la importación','La comprobación previa no permitió continuar. Vuelva a Asovec y revise la copia y la configuración.'],blocked:['Se requiere intervención','El acceso permanece bloqueado por seguridad. Consulte la guía de recuperación; no ejecute artisan up sin verificar los datos.'],released:['Bloqueo retirado por un administrador','Compruebe que el administrador ha finalizado la recuperación y ha levantado el mantenimiento.']};
const reasons={launch_timeout:'El proceso no llegó a iniciar la restauración y se retiró el bloqueo sin modificar la base.',launch_exit:'El proceso terminó antes de iniciar la restauración. Revise PHP CLI y el diagnóstico.',preflight:'Configuración, cola de trabajos, mantenimiento previo o solicitud caducada.',target:'No se pudo confirmar la identidad del destino.',verification:'La copia o el bloqueo de actualización no superó las comprobaciones previas.',maintenance:'No se pudo confirmar la activación del mantenimiento.',import:'No se pudo completar la importación o la recuperación.',postcheck:'Falló una comprobación final o la invalidación de sesiones; compruebe también si hay trabajos restaurados en cola.',finalization:'No se pudo completar la salida del mantenimiento o el registro de estado.'};
const end=new Set(['restored','rolled_back','failed','blocked','released']);
async function poll(){
 if(!/^[a-f0-9]{32}\.[a-f0-9]{64}$/.test(token)){phase.textContent='Enlace de consulta no válido';detail.textContent='Vuelva a la pantalla de copias de seguridad.';return;}
 try{const r=await fetch(location.pathname,{headers:{'X-Asovec-Status':token},cache:'no-store',credentials:'omit',referrerPolicy:'no-referrer'});if(r.status===404){phase.textContent='Consulta caducada o no disponible';detail.textContent='Consulte el historial en Asovec cuando vuelva a estar disponible.';return;}if(!r.ok)throw Error();const s=await r.json();const l=labels[s.phase]||['Estado desconocido','No inicie otra restauración.'];phase.textContent=l[0];detail.textContent=(s.execution==='direct'&&s.phase==='queued'?'Solicitud web registrada; verificando el destino.':l[1])+(s.reason&&reasons[s.reason]?' '+reasons[s.reason]:'');activity.hidden=end.has(s.phase);prior.hidden=!s.prior;prior.textContent=s.prior?'Copia preventiva: '+s.prior:'';updated.textContent='Última actualización: '+new Date(s.updated_at*1000).toLocaleString('es-ES')+(s.worker_pid?' · PID: '+s.worker_pid:'')+(Number.isInteger(s.exit_code)?' · Salida CLI: '+s.exit_code:'');const age=Date.now()/1000-s.updated_at;warning.hidden=!(s.phase==='blocked'||(s.phase==='queued'&&age>180)||(!end.has(s.phase)&&age>(s.execution==='direct'?180:10800)));warning.textContent=(s.execution==='direct'?'La importación directa está sujeta a los límites del servidor web. No repita una operación cuyo resultado no esté confirmado. ':'')+'Una solicitud que no comenzó caduca de forma segura tras cinco minutos si los bloqueos lo permiten. Si ya empezó o requiere intervención, consulte la guía de recuperación. No inicie otra restauración ni elimine archivos de bloqueo.';back.hidden=!['restored','rolled_back','failed','released'].includes(s.phase);if(!end.has(s.phase))setTimeout(poll,2500);
 }catch(e){phase.textContent='Conexión temporalmente no disponible';detail.textContent='La restauración puede seguir en curso. Se volverá a consultar automáticamente.';setTimeout(poll,5000);}}
poll();
</script></body></html>
HTML, 200, $headers + ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
