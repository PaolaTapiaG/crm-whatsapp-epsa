# Operación de expedientes y WhatsApp

## Atención en el CRM

**Expedientes** permite consultar por separado reclamos directos y emergencias, buscar folios, ver plazos y abrir el historial. Desde un chat de WhatsApp se puede registrar una atención y vincularla con la recepción original. Para oficina, papel, llamada manual o SMS, se usa **Nueva atención**.

| Actuación | Registro en el CRM |
| --- | --- |
| Validar clasificación | Tipo de atención, contacto, responsable, datos de referencia y fecha tentativa de respuesta. El campo ODECO conserva el número previamente asignado por el procedimiento institucional. |
| Registrar constancia | Fecha, canal y referencia de la entrega efectuada. Se conserva el actor que la registró. |
| Derivar una emergencia | Fecha, área técnica y referencia de la derivación efectuada. Se conserva para el cierre del expediente. |
| Resolver | Resultado, antecedentes, fundamento, acciones, fecha y responsable. |
| Comunicar | Fecha y medio por el que se comunicó el resultado, con la referencia de respaldo. |
| Cerrar o reabrir | El cierre de un reclamo exige constancia, resolución y comunicación. Una reapertura conserva el folio y el historial de lo actuado. |

Para continuar la atención de WhatsApp en oficina, busca el folio y elige **Registrar seguimiento**. Para continuar en WhatsApp un caso registrado en oficina, abre **Expedientes** desde el chat del mismo contacto, selecciona el expediente y registra el seguimiento por WhatsApp. El historial conserva el folio, el canal original, las fechas y el operador. Si se intenta registrar de nuevo el último mensaje de un chat como origen de un expediente, el CRM recupera el registro previo.

El funcionario identifica el plazo del reclamo al registrarlo o validar su clasificación. El calendario de referencia cuenta tres días hábiles para interrupciones del servicio o alteraciones graves y quince para los demás reclamos. El seguimiento de la comunicación comienza al registrar la resolución y usa cinco días hábiles como referencia. Las fechas se calculan en horario de Bolivia desde la actuación correspondiente. Para incluir feriados, configura `CRM_ODECO_HOLIDAYS` con las fechas nacionales y locales aplicables, separadas por comas. Si la lista está vacía, el cálculo solo omite sábados y domingos. La emergencia tiene un objetivo operativo de 24 horas desde la recepción original y requiere coordinación inmediata con el área técnica.

El derecho a reclamar se enmarca en la Ley N.º 453 y el marco sectorial está en la Ley N.º 2066. La RAR AAPS N.º 476/2024 aprueba un reglamento dirigido a EPSA reguladas en centros urbanos. Para El Portillo, la categoría y aplicabilidad se deben confirmar con la EPSA y la AAPS antes de usar los controles como procedimiento oficial. Los artículos 17–19 describen formularios y registros, el 26 la atención de emergencia y los artículos 27–35 el trámite directo y la segunda instancia.

El piloto mantiene desactivados `CRM_ACCOUNT_LOOKUP_ENABLED` y `CRM_COLLECTIONS_ENABLED`. La consulta sobre una cuenta concreta se deriva a un operador y se gestiona previa verificación de identidad. La base de conocimiento contiene información general aprobada por la EPSA.

En los expedientes por factura elevada, la marca del CRM avisa al operador para que coordine con facturación y registre lo actuado. Las retenciones de facturas, los correlativos oficiales, los formularios aprobados, la documentación de segunda instancia y los reportes formales a la AAPS se gestionan conforme al protocolo de la entidad. El folio de seguimiento interno sigue el formato `TKT-AAAA-ID`.

[Ley N.º 2066 en la Gaceta Oficial](https://gacetaoficialdebolivia.gob.bo/normas/verGratis_gob/36100) · [Ley N.º 453 en la Gaceta Oficial](https://gacetaoficialdebolivia.gob.bo/normas/buscar/453) · [D.S. N.º 27172, arts. 54–59](https://gacetaoficialdebolivia.gob.bo/normas/descargarPdf/24727#page=13) · [RAR AAPS N.º 476/2024](https://www.aaps.gob.bo/wordpress/wp-content/uploads/Documentacion/ResolucionesAdministrativasRegulatorias/RAR_476_2024.pdf) · [Preguntas frecuentes de la AAPS](https://www.aaps.gob.bo/wordpress/index.php/preguntas-frecuentes-odeco/)

## Flujo n8n

El archivo [odeco-plazos.json](../automations/n8n/odeco-plazos.json) ejecuta una revisión cada cinco minutos. Laravel registra una alerta interna al entrar en las seis horas previas al plazo y otra al vencer, según corresponda resolver el caso o comunicar una resolución. También registra una alerta para cada emergencia pendiente de derivación técnica. Las ejecuciones repetidas conservan una única alerta para la fase vigente de cada caso. La respuesta al flujo devuelve conteos agregados, sin datos de socios o números de teléfono.

1. Configura un secreto propio en `CRM_ODECO_AUTOMATION_TOKEN` en el entorno del backend.
2. Importa el JSON desde el editor de n8n. En **Registrar alertas en el CRM**, coloca la URL HTTPS real del backend y selecciona una credencial **Bearer Auth** con el valor del secreto.
3. Ejecuta **Prueba manual** contra una base de prueba. Verifica que la segunda ejecución del mismo plazo devuelva cero alertas nuevas. Publica el flujo al terminar el ensayo.

[Importación de workflows n8n](https://docs.n8n.io/workflows/export-import/) · [Schedule Trigger](https://docs.n8n.io/integrations/builtin/core-nodes/n8n-nodes-base.scheduletrigger/)

## Envío y actualización de WhatsApp

Vercel sirve el frontend y su proxy reenvía `/api/*` a Laravel en Render. Meta puede apuntar su webhook HTTPS directamente al backend. El chat activo comprueba cambios aproximadamente cada 2 segundos en primer plano y la lista cada 4. Si el contenido no cambió, Laravel devuelve una respuesta 304 sin reenviar el historial. Al regresar a la pestaña se comprueba el estado de nuevo.

El envío de texto desde la bandeja guarda un intento en cola y responde HTTP 202 antes de contactar a Meta. El operador ve el estado del intento y, cuando Meta entrega sus eventos, el estado de entrega. Un envío sin confirmación requiere comprobar el historial antes de redactar otro. Las respuestas automáticas del agente siguen la cola de recepción y los adjuntos manuales conservan su flujo de carga.

### Configuración de ensayo o publicación

1. Publica primero el backend. En Render, la imagen Docker aplica las migraciones al arrancar antes de iniciar el servidor y los workers. Para otros entornos, aplica `php artisan migrate --force` o habilita `CRM_MIGRATE_ON_START=true`. Usa cuentas individuales con `CRM_AUTH_ENABLED=true`.
2. Con PostgreSQL, usa `QUEUE_CONNECTION=database` y `WHATSAPP_OUTBOUND_CONNECTION=database`. Configura `WHATSAPP_OUTBOUND_QUEUE=whatsapp-outbound` y `DB_QUEUE_RETRY_AFTER=120` o un valor superior. Web y workers deben compartir base y variables de WhatsApp. El webhook guarda el mensaje y el trabajo en la misma transacción al usar la misma base de datos para ambos.
3. La imagen Docker inicia el servicio web y los dos workers. Si el entorno ya usa workers externos, fija `CRM_EMBEDDED_WORKERS=false` y ejecuta ambos procesos por separado con la misma configuración.

   ```sh
   php artisan whatsapp:work inbound
   php artisan whatsapp:work outbound
   ```

4. Apunta Meta a `https://crm-whatsapp-epsa.onrender.com/api/v1/whatsapp/webhook` y conserva Vercel como URL de la bandeja. Usa un número de prueba para verificar el ingreso, el estado en cola y la confirmación de entrega.

Render Free suspende el servicio tras períodos de inactividad. Los workers incluidos en el contenedor se detienen junto con el servicio web. Para medir la demora, compara el mismo endpoint por el dominio directo de Laravel y por Vercel. En los registros, `webhook_ms` mide el procesamiento hasta guardar cada mensaje en el CRM, `meta_event_age_seconds` mide la antigüedad del evento a su recepción, `queue_ms` estima la espera hasta iniciar el envío y `provider_ms` mide el tiempo que tarda en responder la solicitud al proveedor.

[Reescrituras a un origen externo en Vercel](https://vercel.com/docs/routing/rewrites) · [Suspensión por inactividad en Render Free](https://render.com/docs/free#spinning-down-on-idle) · [Background workers en Render](https://render.com/docs/background-workers)
