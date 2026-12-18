# Evolucion del agente EPSA

## Diagnostico y arquitectura

Laravel 12 / PHP 8.2, React 18 / Vite 5, FastAPI, PostgreSQL y WhatsApp Cloud API ya integran el CRM. Laravel conserva la autoridad sobre clientes, casos, permisos, conocimiento publicado y entrega de respuestas. El microservicio usa LangGraph para clasificar y validar las respuestas del proveedor; no recibe acceso SQL ni ejecuta acciones financieras.

La configuracion anterior del frontend era local al navegador. El nuevo perfil persiste en Laravel y conserva versiones inmutables. El contexto anterior se limitaba a cinco mensajes; ahora se recupera historial del mismo cliente y canal con un limite configurable. La cola de WhatsApp serializa trabajos por remitente y permite agrupar mensajes de texto en una ventana corta.

## Implementacion y estado

1. Configuracion, seguridad y modos: migracion agent_profiles, controlador AgentProfileController, componente AgentProfileSection. Modos apagado, supervisado, semiautonomo y autonomo. El modo anterior permanece disponible para compatibilidad.
2. FastAPI: contrato existente de completions y transcripcion; agent_graph.py ejecuta inferencia y valida formato. Dockerfile del microservicio disponible.
3. Memoria: historial persistente de PostgreSQL por cliente y canal. FastAPI admite checkpoints PostgreSQL mediante AGENT_CHECKPOINT_DSN en hilos aislados; su prueba de integracion real requiere PostgreSQL. Redis se incluye en Compose, pero el almacenamiento de memoria temporal y resumen automatico siguen pendientes.
4. Conocimiento: editor administrativo de articulos, fuente, vigencia, huella de contenido y busqueda semantica opcional con proveedor compatible OpenAI. La migracion PostgreSQL habilita pgvector y el motor utiliza distancia coseno. Los articulos modificados o vencidos quedan excluidos del indice; se requiere reindexar tras cambios. PDF/Word, fragmentacion y versionado documental pendientes.
5. Acciones: registro de casos y derivacion existentes, con control de propiedad humana y deduplicacion de borradores. Herramientas financieras permanecen sujetas a verificacion humana. Catalogo ampliado de herramientas y verificaciones de identidad pendientes.
6. WhatsApp: agrupacion configurable AGENT_GROUP_SECONDS (0 a 10 segundos, por defecto 3). Los mensajes originales permanecen registrados. Se conserva la ventana de entrega y el bloqueo de conversaciones asignadas.
7. Multimodal y omnicanal: se conservan transcripcion, vision, voz y registro presencial existentes. La inferencia real depende de credenciales y modelos autorizados.
8. Evaluacion: pruebas de perfil, restauracion, previsualizacion, agrupacion, vigencia del conocimiento y suite de regresion. Se registran tiempos de procesamiento y conteos reales de borradores. Metricas de tokens, costos, pruebas de carga, feedback y evaluacion de calidad aun pendientes.
9. n8n: se conserva el workflow de plazos ODECO; otros workflows solicitados pendientes. No se modifica la normativa institucional sin verificar fuentes oficiales.

## Instalacion local

Aplicar migraciones en una base de desarrollo, ejecutar composer install y php artisan test. El frontend usa npm install y npm run build. El microservicio usa pip install -r requirements.txt y python -m pytest. Para ejecutarlo: uvicorn main:app --host 127.0.0.1 --port 8001. Configurar AGENT_AI_URL, AGENT_AI_TOKEN y los modelos con valores compatibles en los entornos correspondientes. Configurar AGENT_CHECKPOINT_DSN solo con una base de datos privada autorizada para conservar contexto y AGENT_EMBEDDING_URL, AGENT_EMBEDDING_MODEL y AGENT_EMBEDDING_TOKEN para indexar articulos publicados. El servicio de embeddings recibe texto de articulos y consultas canonicas, nunca credenciales. No introducir secretos en el repositorio.

Rutas administrativas autenticadas: GET /api/v1/agent-profile; POST /api/v1/agent-profile; POST /api/v1/agent-profile/{profile}/restore; POST /api/v1/agent-profile/preview. El playground no crea casos ni envia mensajes.

## Validacion de integracion (18/12/2026)

- Docker Desktop iniciado. PostgreSQL 17 con pgvector y Redis 7 ejecutados en contenedores de prueba separados, sin utilizar Neon de produccion.
- 78 pruebas Laravel / 385 aserciones aprobadas sobre PostgreSQL real; se corrigio el identificador de auditoria de modelos enlazados.
- 4 pruebas Python aprobadas, incluida persistencia de checkpoints entre conexiones y expiracion de claves Redis. El proveedor LLM sigue sustituido por respuestas controladas en estas pruebas.
- Imagen FastAPI compilada y frontend compilado. Se incorporo importacion autenticada de PDF, DOCX y TXT como borradores, con limites de archivo y texto. La publicacion queda a cargo del administrador.
- Redis recibe contexto operativo limitado de inferencia con expiracion de 15 minutos; el historial definitivo permanece en Laravel. Faltan recuperacion de memoria semantica individual y resumen automatico.
- No se han validado inferencia Groq, embeddings comerciales, entrega WhatsApp real, n8n ni notificaciones Android en esta fase. El catalogo completo de herramientas transaccionales, evaluaciones de funcionarios y mediciones de carga siguen pendientes.

## Produccion

### Memoria vectorial individual

La migracion agent_memory_vectors guarda los embeddings asociados al mensaje original. La recuperacion filtra cliente, canal, mensajes eliminados, modelo, vigencia y huella del texto antes de entregar referencias al agente. El proveedor se configura independientemente del RAG institucional mediante AGENT_MEMORY_EMBEDDING_URL, AGENT_MEMORY_EMBEDDING_MODEL y AGENT_MEMORY_EMBEDDING_TOKEN. Sin proveedor, se conserva el historial y la recuperacion lexical. El procesamiento de embeddings de mensajes de clientes debe estar autorizado por la EPSA. No exponer Ollama local a Internet.

Prueba real: Qwen3-embedding:0.6b, 1024 dimensiones, PostgreSQL con pgvector; recuperacion por sinonimos y aislamiento de otro cliente aprobados. Groq: seis escenarios reales aprobados, incluyendo continuacion de una referencia, reclamo reiterado y solicitud multiple (0.84-0.98 s de inferencia y decision). El primer arranque de Ollama tuvo una latencia superior al limite; con el modelo cargado la prueba de integracion fue satisfactoria. Para produccion se requiere un endpoint accesible desde Render y una politica de retencion de datos aprobada. No se ha verificado ese proveedor en Render.

Cloudflare Workers AI: configurar CLOUDFLARE_ACCOUNT_ID y CLOUDFLARE_AI_TOKEN exclusivamente en el entorno del backend. El modelo predeterminado es @cf/qwen/qwen3-embedding-0.6b, con API compatible OpenAI. Las configuraciones explicitas AGENT_EMBEDDING_* y AGENT_MEMORY_EMBEDDING_* permiten cambiar de proveedor. La prueba real con Cloudflare y pgvector fue aprobada: 1024 dimensiones, similitud de frases de ejemplo 0.707 y diagnostico de 1746 ms. La indexacion de nuevos mensajes se ejecuta en la cola agent-memory, con prioridad inferior a los envios de WhatsApp. En Configuracion, los administradores pueden comprobar el servicio con una prueba sintetica e indexar el historial por lotes de 25 mensajes.

Antes de publicar, revisar la migracion aditiva, respaldar la base, verificar los workers y proveedor de inferencia, probar con un numero autorizado y comprobar notificaciones. El rollback funcional puede restaurar una version anterior del perfil. No ejecutar rollback destructivo sobre tablas con datos. La integracion local de PostgreSQL, pgvector y Redis se ha probado; no se declara verificada la configuracion de esos servicios en Render ni el despliegue real de la nueva version.
