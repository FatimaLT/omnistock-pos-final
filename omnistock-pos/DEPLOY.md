# Cierre de despliegue y seguridad

Esta guía es el preflight obligatorio antes de autorizar un push. No publiques cambios hasta completar la verificación de Railway y confirmar los resultados.

## Arquitectura

`Navegador → Render (Docker, PHP 8.3 y Apache) → Railway MySQL`

Render sirve la aplicación PHP y se conecta a Railway para leer y guardar datos. Las variables de aplicación y credenciales se configuran en el panel de Render; no se agregan a `render.yaml`, al repositorio ni al frontend.

## Variables en el panel de Render

En **Render → servicio web → Environment**, configura cada valor según el entorno. No copies valores secretos en tickets, commits, capturas ni este documento.

| Variable | Configuración |
|---|---|
| `FEATURE_BRANCH_ADMIN` | `0` por defecto; `1` habilita la administración de sucursales. |
| `FEATURE_AI` | `0` por defecto; debe ser `1` para mostrar el asistente. |
| `ANTHROPIC_API_KEY` | Secreto del servidor; nunca incluirlo en código, HTML, JavaScript o logs. |
| `ANTHROPIC_MODEL` | ID de un modelo habilitado en la cuenta de Anthropic. |
| `AI_MONTHLY_BUDGET_USD` | `2` como límite estimado de la aplicación. |
| `AI_MAX_REQUESTS_PER_USER_DAY` | `10` solicitudes máximas por usuario al día. |
| `AI_INPUT_COST_PER_MTOK` | Tarifa de entrada por millón de tokens del modelo elegido. |
| `AI_OUTPUT_COST_PER_MTOK` | Tarifa de salida por millón de tokens del modelo elegido. |
| `OMNISTOCK_TRANSFER_BANK` | Banco que se muestra a clientes al elegir transferencia. |
| `OMNISTOCK_TRANSFER_CLABE` | CLABE de 18 dígitos de la cuenta que recibirá transferencias. |
| `OMNISTOCK_TRANSFER_HOLDER` | Titular que se muestra para la transferencia. |
| `OMNISTOCK_TRANSFER_CONCEPT` | Concepto sugerido para pagos de la tienda. |
| `FEATURE_CHECKOUT` | `0` por defecto; `1` habilita `/checkout.php` en modo demo. |
| `CHECKOUT_PLAN_PRICE` | Precio aprobado para mostrar. Si está vacío, el plan muestra `0.00`; el checkout sigue sin cobrar. |
| `CHECKOUT_RATE_LIMIT_PER_IP` | `3` intentos por IP durante la ventana deslizante; solo aumenta el límite si existe una necesidad operativa justificada. |
| `CHECKOUT_RATE_LIMIT_WINDOW_SECONDS` | `600` segundos (10 minutos). |
| `CHECKOUT_RATE_LIMIT_HASH_KEY` | Secreto server-side aleatorio de al menos 32 caracteres. Es obligatorio al habilitar checkout; se almacena solo un HMAC de la IP, no la IP en claro. |
| `TRUST_PROXY` | `0` por defecto. Usa `1` solo cuando se haya confirmado que el proxy confiable de Render sobrescribe/añade la IP real al final de `X-Forwarded-For`. |

La IA queda en **“IA no configurada”** hasta que estén completos la clave, el modelo y las dos tarifas positivas del modelo elegido. La aplicación rechaza presupuestos mayores de `2 USD` y límites diarios mayores de `10` solicitudes por usuario. Antes de llamar a Anthropic reserva una estimación conservadora del costo máximo de esa solicitud; una solicitud fallida puede conservar esa reserva y reducir el saldo disponible hasta el cambio de mes. El límite de `2 USD` de la aplicación es un segundo candado estimado: configura también un tope duro mensual de `2 USD` en la consola de Anthropic. No confíes únicamente en el límite de la aplicación.

El checkout del Plan 3 registros es solo demostrativo: no integra un proveedor, no cobra dinero real, no solicita tarjetas y no envía correos. Acepta como máximo tres POST por sesión y, por defecto, tres por IP en diez minutos; los intentos fallidos y exitosos cuentan. No lo habilites sin definir `CHECKOUT_RATE_LIMIT_HASH_KEY`.

## Migraciones

Las migraciones aditivas v1–v15 se ejecutan automáticamente cuando la aplicación establece su primera conexión a la base de datos —normalmente durante el primer login después del deploy—, **no durante el despliegue en Render**. La v11 agrega `resenas.branch_id` nullable; la v12 agrega el rate limit persistente y protecciones de ciclo de vida; la v13 agrega pedidos en línea; la v14, recogida, notificaciones y encuestas; y la v15 agrega método/estado de pago, referencia única y fecha de pago a pedidos. La inicialización usa el lock de esquema existente. No ejecutes DDL manualmente en Railway.

## Protección de cuentas demo antiguas

Las cuentas de checkout solo pueden ser elegibles después de 30 días y si no han iniciado sesión, no tienen actividad operativa detectada y no son administradores. La limpieza solo marca la cuenta como desactivada; nunca borra físicamente usuarios, compras ni relaciones. Para revisar candidatos, ejecuta desde la raíz de la aplicación:

```powershell
php bin/cleanup-demo-accounts.php --dry-run
```

Revisa el conteo y la huella que devuelve. `--apply <huella-confirmada>` desactiva únicamente el conjunto que coincida con esa revisión; el programa vuelve a comprobar la huella antes y durante el procesamiento por lotes. En producción, el comando además exige `--confirm-production-backup-and-authorization`; úsalo únicamente después de verificar un respaldo/snapshot recuperable y obtener autorización explícita. Si cambió la elegibilidad, el comando se detiene y exige repetir el dry-run.

## Checklist obligatorio antes del push

1. Crea y confirma un respaldo o snapshot reciente de la base de Railway. No continúes si no hay una copia recuperable.
2. En la consola de Railway, ejecuta las consultas de solo lectura de [`scripts/railway-preflight.sql`](./scripts/railway-preflight.sql). Conserva y pega la salida completa para revisión, sin credenciales.
3. Interpreta `tipo_usuario` junto con las versiones registradas:

   | Estado observado | Decisión |
   |---|---|
   | Versiones 1–6 y `tipo_usuario` es `ENUM('vendedor','admin')`, `Null = NO`, `Default = vendedor` | Continuar con el preflight. La migración v7 puede agregar el rol cliente. |
   | Versión 7 presente y `tipo_usuario` incluye `cliente` | Continuar; esa es la definición esperada después de la migración v7. |
   | Tabla `omnistock_schema_migrations` ausente | Tratar como base nueva; continuar únicamente después de confirmar un respaldo/snapshot y revisar que las consultas restantes correspondan al esquema esperado. |
   | Sin versión 7 y `tipo_usuario` tiene otro tipo, permite `NULL` o no tiene `Default = vendedor` | **DETENERSE y reportar**. No modificar Railway a ciegas. |

   Si la versión 7 está registrada pero `tipo_usuario` no incluye `cliente`, detente y reporta también. La validación estricta del esquema original de v7 solo aplica cuando la versión 7 aún no está registrada.
4. Comprueba que no hay claves reales versionadas en el repositorio. Si aparece una coincidencia, no la pegues en el chat ni la registres en una captura; detén el release y rota la clave expuesta.
5. Espera la revisión explícita del respaldo y de la salida de Railway, y la autorización explícita del usuario antes de publicar. El comando de publicación, que no debe ejecutarse hasta recibir esa autorización, es:

   ```powershell
   git push origin main
   ```

## Checklist después del deploy

- Inicia sesión con la cuenta admin autorizada.
- Compara el conteo de productos con el snapshot anterior; debe ser el mismo.
- En un entorno y momento autorizados, verifica el flujo de venta POS y la actualización esperada del stock de prueba.
- Abre reportes y confirma que cargan sin errores.
- Comprueba el mapa y la administración de sucursales según el valor de `FEATURE_BRANCH_ADMIN`.
- Comprueba `/tienda.php` y `/api/products.php` con datos reales. Valida recogida, seguimiento, disponibilidad de los datos de transferencia y sus estados; usa solo pedidos de prueba autorizados.
- Con `FEATURE_CHECKOUT=0`, confirma que `/checkout.php` responde 404. Si se habilita para una demostración, confirma el banner de pago demo y que no existe captura de tarjetas.
- Confirma el estado de la IA: con `FEATURE_AI=1` y configuración incompleta muestra “IA no configurada”; con `FEATURE_AI=0` permanece deshabilitada. Las sugerencias de la tienda deben limitarse al historial del cliente autenticado y al catálogo disponible.
- Revisa los logs de Render por errores sin copiar secretos ni datos de usuarios al reporte.

## Rollback

Si el release presenta errores, vuelve a desplegar en Render el commit anterior conocido como estable y verifica el login y el catálogo. Las migraciones v1–v15 son aditivas y conservan filas existentes; no elimines ni reviertas manualmente tablas, columnas, índices o datos durante el rollback.

## Limitaciones conocidas

- Los tres métodos de pago de la tienda son demostrativos: tarjeta no realiza un cargo y el estado de una transferencia requiere verificación manual; la aplicación no confirma depósitos.
- La notificación del navegador requiere que la pestaña esté abierta; no se implementa push con la app cerrada. Los mapas interactivos dependen de Leaflet/OSM y de la conexión a sus mosaicos.
- La IA es opcional, requiere configuración server-side y tiene un límite estimado en la aplicación; el límite duro se fija aparte en Anthropic.
- La imagen Docker no incluye explícitamente la extensión PHP cURL. El cliente de IA tiene un fallback HTTPS por streams con validación TLS; la disponibilidad depende de que `allow_url_fopen` y OpenSSL estén activos en el runtime.
- El preflight de Railway no se ha ejecutado como parte de esta guía; requiere un respaldo, la salida de las consultas y revisión antes del push.
