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
| `FEATURE_CHECKOUT` | `0` por defecto; `1` habilita `/checkout.php` en modo demo. |
| `CHECKOUT_PLAN_PRICE` | Precio aprobado para mostrar. Si está vacío, el plan muestra `0.00`; el checkout sigue sin cobrar. |

La IA queda en **“IA no configurada”** hasta que estén completos la clave, el modelo y las dos tarifas. El límite de `2 USD` de la aplicación es un segundo candado estimado: configura también un tope duro mensual de `2 USD` en la consola de Anthropic. No confíes únicamente en el límite de la aplicación.

El checkout del Plan 3 registros es solo demostrativo: no integra un proveedor, no cobra dinero real, no solicita tarjetas y no envía correos.

## Migraciones

Las migraciones aditivas v1–v10 se ejecutan automáticamente cuando la aplicación establece su primera conexión a la base de datos —normalmente durante el primer login después del deploy—, **no durante el despliegue en Render**. Las migraciones v7–v10 también corren en esa primera conexión, no durante el deploy. La inicialización usa el lock de esquema existente. No ejecutes DDL manualmente en Railway.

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
- Con `FEATURE_CHECKOUT=0`, confirma que `/checkout.php` responde 404. Si se habilita para una demostración, confirma el banner de pago demo y que no existe captura de tarjetas.
- Confirma el estado de la IA: con `FEATURE_AI=1` y configuración incompleta muestra “IA no configurada”; con `FEATURE_AI=0` permanece deshabilitada.
- Revisa los logs de Render por errores sin copiar secretos ni datos de usuarios al reporte.

## Rollback

Si el release presenta errores, vuelve a desplegar en Render el commit anterior conocido como estable y verifica el login y el catálogo. Las migraciones v1–v10 son aditivas y no destructivas; no elimines ni reviertas manualmente tablas o datos durante el rollback.

## Limitaciones conocidas

- El checkout es de demostración y no procesa pagos reales.
- La IA es opcional, requiere configuración server-side y tiene un límite estimado en la aplicación; el límite duro se fija aparte en Anthropic.
- La imagen Docker no incluye explícitamente la extensión PHP cURL. El cliente de IA tiene un fallback HTTPS por streams con validación TLS; la disponibilidad depende de que `allow_url_fopen` y OpenSSL estén activos en el runtime.
- El preflight de Railway no se ha ejecutado como parte de esta guía; requiere un respaldo, la salida de las consultas y revisión antes del push.
