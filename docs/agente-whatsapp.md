# Agente de WhatsApp de EPSA El Portillo

## Mensajes de prueba

El webhook de Meta verifica la firma, guarda el mensaje y lo deriva a la cola `whatsapp`. El agente de Laravel usa Groq para interpretar el español informal y los errores de escritura, describir fotos JPG o PNG y transcribir notas de voz en español. Los documentos se conservan en el expediente para revisión. La bandeja muestra el audio, la transcripción y el borrador.

En `supervised`, el operador puede editar, aprobar o descartar el texto desde el chat. En `autonomous`, el sistema envía las respuestas directamente dentro de la ventana de atención de WhatsApp. Si el envío tiene un resultado incierto, el operador puede verificarlo en la conversación antes de volver a responder. Un caso derivado crea un ticket interno en la misma conversación y la intervención del agente se pausa mientras el equipo lleva la atención. Para devolver una conversación al asistente, desasígnala y cambia su estado a `active`.

El asistente responde las preguntas de información general con el texto exacto de un artículo publicado. Un dato personal, un comprobante identificado, un reclamo o una consulta sin información aprobada puede requerir revisión humana. Los tickets creados por el agente son folios internos de seguimiento.

1. Configura `CRM_AUTH_ENABLED=true` y usa una cuenta individual del CRM para revisar borradores. Conserva las credenciales de producción fuera del repositorio.
2. En el entorno de Laravel, configura `WHATSAPP_AGENT_MODE=supervised`, `GROQ_API_KEY`, `WHATSAPP_APP_SECRET`, `WHATSAPP_VERIFY_TOKEN`, `WHATSAPP_PHONE_NUMBER_ID` y `WHATSAPP_ACCESS_TOKEN`. Usa un token de verificación propio y configura en `WHATSAPP_API_URL` la versión de Graph habilitada para la app. Mantén `WHATSAPP_DEV_MODE=false` para el webhook público. `off` conserva la recepción de mensajes y pausa el agente. `legacy` permite conservar el flujo original durante la migración.
3. Desde `backend-laravel`, aplica las migraciones en la base de pruebas y levanta el worker. Si usas la cola en base de datos, configura `QUEUE_CONNECTION=database` y `DB_QUEUE_RETRY_AFTER=120` o superior.

   ```powershell
   php artisan config:clear
   php artisan migrate
   php artisan queue:work --queue=whatsapp,default --tries=3 --timeout=90
   ```

   Tras cambiar la configuración en un entorno donde el worker ya está ejecutándose, reinícialo con `php artisan queue:restart`.

4. En Meta, configura `https://TU-DOMINIO/api/v1/whatsapp/webhook` como callback HTTPS y suscríbete a `messages`. Usa primero un número de prueba.
5. Publica horarios, ubicación, tarifas generales y procedimientos confirmados por la EPSA. Prueba una consulta con errores de escritura, una foto de una fuga sin datos personales, una nota de voz, un pedido de operador y una pregunta cuya respuesta no esté en la base de conocimiento.

## Servicio FastAPI

El directorio [ai-service](../ai-service) contiene el servicio de inferencia para el piloto. FastAPI envía a Groq la solicitud de clasificación o transcripción preparada por Laravel. Laravel verifica la firma de WhatsApp, aplica las reglas de derivación, consulta los artículos aprobados y registra los expedientes.

1. Instala las dependencias de `ai-service/requirements.txt` en un entorno Python.
2. Configura `GROQ_API_KEY` y un secreto `AGENT_AI_TOKEN` en el servicio FastAPI. Si cambias los modelos de texto, visión o audio, configura las mismas variables `GROQ_AGENT_MODEL`, `GROQ_VISION_MODEL` y `GROQ_AUDIO_MODEL` en ambos servicios.
3. Levanta el servicio desde `ai-service`. Para una prueba local, usa `python -m uvicorn main:app --host 127.0.0.1 --port 8001`.
4. En Laravel, fija `AGENT_AI_URL` a la URL base de FastAPI y `AGENT_AI_TOKEN` al mismo secreto. En un despliegue separado, conecta los servicios por red privada o HTTPS. Reinicia los workers. Si FastAPI devuelve un error, el caso pasa al equipo de atención.

## Base de conocimiento

Usa el token de una cuenta administradora con `GET /api/v1/knowledge-articles`, `POST /api/v1/knowledge-articles` y `PATCH /api/v1/knowledge-articles/{id}`. Cada artículo tiene título, respuesta, palabras clave y estado de publicación. El siguiente ejemplo crea un borrador para que el equipo complete el dato antes de publicarlo.

```json
{
  "title": "Horario de atención de la oficina",
  "keywords": "horario, horarios, atienden, oficina, ventanilla",
  "answer": "Aquí va el horario confirmado por la EPSA.",
  "published": false
}
```

La API de borradores usa `GET /api/v1/drafts?conversation_id=ID`, `POST /api/v1/drafts/{id}/approve` con el campo opcional `text` y `POST /api/v1/drafts/{id}/discard`. La aprobación exige una sesión individual del CRM.

## Supabase

Laravel se conecta directamente a PostgreSQL. Para probar con Supabase, prepara un proyecto de ensayo y configura `DB_CONNECTION=pgsql`, `DB_URL` y `DB_SSLMODE=require`. Usa la cadena de conexión directa si el servidor admite IPv6 o la del **Session pooler** si requiere IPv4. La aplicación y el worker necesitan la misma base. La cuenta de conexión que ejecuta las migraciones debe poder crear tablas y ser su propietaria. Cambiar `DB_URL` por sí solo selecciona otra base. La transferencia de datos del CRM requiere su propia migración.

[Conexión a PostgreSQL en Supabase](https://supabase.com/docs/guides/database/connecting-to-postgres)

## Llamadas entrantes de WhatsApp

El adaptador usa **WhatsApp Business Calling de Twilio**. La voz se atiende por turnos con transcripción y respuesta hablada. En modo supervisado se registra la petición para que el equipo la atienda. En modo autónomo se pueden contestar consultas generales y registrar una derivación. El operador encuentra el historial en **Llamadas**. La derivación genera un seguimiento en el CRM.

1. Usa un remitente de WhatsApp habilitado en Twilio para Calling. Durante el ensayo, usa un remitente de prueba separado del número institucional.
2. Configura una TwiML App en Twilio con la URL de voz `https://TU-DOMINIO/api/v1/whatsapp/voice` por POST y vincúlala al remitente. Configura esa misma URL en `TWILIO_WHATSAPP_VOICE_URL`, el número con código de país en `TWILIO_WHATSAPP_VOICE_NUMBER`, y el SID y token en `TWILIO_ACCOUNT_SID` y `TWILIO_AUTH_TOKEN`.
3. Haz una llamada desde la aplicación de WhatsApp. Comprueba el saludo, la respuesta hablada y el expediente en la bandeja de llamadas.

Las fotos y notas de voz analizadas se envían a Groq. Twilio transcribe la voz de las llamadas. Durante el piloto usa datos ficticios o autorizados y evita enviar documentos de identidad o información bancaria.

[WhatsApp Business Calling en Twilio](https://www.twilio.com/docs/voice/whatsapp-business-calling) · [Modelos de Groq](https://console.groq.com/docs/models)
