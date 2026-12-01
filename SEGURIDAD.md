# Consideraciones de Seguridad — HuellaVet

Las medidas siguen el diagrama de arquitectura v3 (`docs/arquitectura/Arquitectura HuellaVet v3.pdf`). El sistema se despliega en tres plataformas gratuitas:

| Parte | Dónde corre |
|---|---|
| Frontend (SPA: HTML, CSS y JavaScript) | **Vercel**, que además reenvía todo lo que empieza con `/api/` a Render |
| API Gateway (Nginx) + los cinco módulos (Backend, Pacientes, Inventario, Adopciones y Reportes) | **Render**: un único servicio web, armado con Docker. Adentro hay un **contenedor** (una "caja" con su propio sistema operativo mínimo y los programas instalados) donde corren Nginx y un proceso PHP separado por módulo |
| Base de datos MySQL (única) | **Aiven**, plan gratuito |

Los servicios externos son MercadoPago y WhatsApp. Las tareas programadas las dispara **GitHub Actions**.

## Red
- **HTTPS/TLS** (TLS es el protocolo que cifra la conexión, y HTTPS es HTTP sobre TLS) en todo lo que viaja por internet:
  - entre el navegador y Vercel;
  - entre Vercel y Render;
  - entre los módulos y la base de Aiven.

  Los certificados los ponen y los renuevan Vercel y Render. Si alguien entra por `http://`, lo **redirigen a `https://`** (lo mandan automáticamente a la versión cifrada).
- **Recorrido de un pedido:**

  ```
  Navegador ──HTTPS──> Vercel ──HTTPS──> Render ──HTTP (dentro de Render)──> Nginx ──(127.0.0.1)──> PHP del módulo ──SSL──> MySQL en Aiven
  ```

  - Render **termina TLS** (tiene el certificado, descifra el tráfico HTTPS que llega y se lo pasa al contenedor).
  - **Dentro del contenedor, entre el API Gateway (Nginx) y los módulos, no se cifra.** Nginx le pasa el pedido al proceso PHP del módulo por `127.0.0.1` (localhost: la propia máquina, sin salir a ninguna red). Para interceptar ese tramo, alguien tendría que estar ya dentro del contenedor, así que cifrarlo no agrega protección.
- **API Gateway (Nginx)**: es la única puerta hacia los módulos. Los procesos PHP de los módulos escuchan solo en `127.0.0.1`, cada uno en su puerto (por ejemplo Backend en `127.0.0.1:9001` e Inventario en `127.0.0.1:9002`). Desde afuera del contenedor no se puede llegar a ellos.
- **Firewall** (filtro que decide qué conexiones de afuera se aceptan): lo maneja Render. El contenedor expone un único puerto, el de Nginx; todo lo demás queda cerrado.
- **CORS** (regla del navegador que impide que una página de un dominio lea respuestas de una API de otro dominio, salvo que la API lo permita): **no se habilita para ningún origen**.
  - El **origen** es la dirección del sitio desde el que se cargó la página que hace el pedido: protocolo, dominio y puerto, por ejemplo `https://huellavet.vercel.app`. No es la IP de un módulo.
  - La "API" son las direcciones `https://huellavet.vercel.app/api/...`. Vercel las reenvía a Render, y ahí el API Gateway (Nginx) las pasa a cada módulo. Por ejemplo, `/api/pacientes/...` va a Pacientes y `/api/tienda/...` va a Inventario.
  - Como el navegador pide la página y la API a la misma dirección (`huellavet.vercel.app`), para él es un solo sitio y no necesita CORS. Al no habilitarlo, el navegador bloquea por defecto a cualquier otro sitio.
  - **Ejemplo:**
    1. Ana inicia sesión en `https://huellavet.vercel.app`. Su navegador guarda la cookie con su JWT.
    2. En "Mis mascotas", el JavaScript del frontend pide `https://huellavet.vercel.app/api/pacientes/mascotas`. Vercel se lo pasa a Render, Nginx se lo pasa a Pacientes y Pacientes le devuelve sus mascotas. Todo bien.
    3. Sin cerrar sesión, Ana entra a otro sitio, `https://sitio-trucho.com`. Esa página tiene un JavaScript escondido que, desde el navegador de Ana, pide `https://huellavet.vercel.app/api/pacientes/mascotas`.
    4. **Sin CORS**, ese JavaScript podría leer la respuesta con los datos de Ana y mandárselos al dueño del sitio trucho.
    5. **Con CORS**, antes de dejar que la página lea la respuesta, el navegador se fija desde qué orígenes permite HuellaVet que se lean sus datos. HuellaVet no permite ningún origen ajeno. Como la página que pregunta es de `sitio-trucho.com`, el navegador la bloquea.
- Las **rutas internas** `/internal/*` (endpoints que solo usan los módulos entre sí) quedan bloqueadas en el API Gateway (Nginx) para todo pedido que llegue de afuera: reciben `404`.
  - Nginx tiene una sola entrada, la **pública**, que recibe los pedidos de Render y bloquea `/internal/*`. Los módulos no pasan por ella para llamarse entre sí: llaman directo al proceso del otro módulo en `127.0.0.1` (ver abajo).
- La comunicación entre módulos se autentica con **tokens de servicio**.
  - Un token de servicio es una contraseña larga y aleatoria que identifica a un módulo, no a una persona.
  - No se obtiene de ningún servicio en tiempo de ejecución. El equipo lo genera una sola vez, por ejemplo con `openssl rand -hex 32`, y lo carga en las variables de entorno del módulo que llama y de los módulos que lo reciben (ver Sistema Operativo).
  - El módulo que llama lo envía en el header `X-Servicio-Token`, y el destino lo compara con el suyo. Si falta o no coincide, responde `401`.
  - **Entrega final, lo implementado:** un único token, `INTERNAL_TOKEN`, compartido por los módulos que se llaman entre sí. El proceso del Gateway arranca sin él (`env -u INTERNAL_TOKEN` en `docker/iniciar.sh`). No llegamos a separar un token por módulo (con `403` si ese módulo no tiene permiso para el endpoint): queda como mejora.
  - Los endpoints internos no aceptan el **JWT** de un usuario (ver Aplicación), y los públicos no aceptan tokens de servicio.

  | Destino | Endpoint interno | Quién lo llama |
  |---|---|---|
  | Inventario | `POST /internal/stock/descontar` | Pacientes, al finalizar una consulta |
  | Backend | `POST /internal/notificaciones` | Pacientes, Inventario, Adopciones y Reportes, para dejar un aviso |
  | Pacientes | `POST /internal/mascotas/{id}/transferir` | Adopciones, al completar una adopción |
  | Pacientes | `POST /internal/turnos/{id}/cancelar-chequeo` | Adopciones, al dar de baja una publicación con el chequeo programado |

- **Huellitas** (el programa de puntos de `HUELLITAS.md`) no llegó a implementarse: no hay endpoints ni movimientos de puntos, así que tampoco hay nada que proteger. Si se hace, sus endpoints internos (acreditar, reservar, confirmar, liberar y devolver) seguirían las mismas reglas.

- Las llamadas internas entre módulos van por HTTP directo al proceso del módulo destino en `127.0.0.1` (por ejemplo, Pacientes llama a Inventario en `127.0.0.1:9002`): no pasan por la entrada pública de Nginx ni salen del contenedor.
- **Si el módulo destino no responde, nada queda a medias:**
  - **si la llamada es necesaria para la operación** (descontar stock, transferir la mascota), la operación entera se cancela y el usuario ve un mensaje para reintentar. Por ejemplo, si Inventario no responde, la consulta queda abierta y el veterinario vuelve a tocar "Finalizar consulta";
  - **si es un efecto secundario** (dejar un aviso), la operación principal se completa y el error queda en el log. Los WhatsApp que no salieron los reintenta la tarea programada. Si el aviso de pago de MercadoPago no se puede procesar, se le responde con error y MercadoPago lo vuelve a enviar más tarde.
- **Tareas programadas**: GitHub Actions las dispara (ver "Tareas programadas" en el README del ApiGateway): `POST /api/notificaciones/tareas/enviar` (Backend), `POST /api/tienda/tareas/vencer` y `POST /api/inventario/tareas/vencer-lotes` (Inventario) y `POST /api/reportes/tareas/diaria` (Reportes).
  - Esas rutas exigen un **token de tareas** propio en el header `X-Tarea-Token`, comparado en tiempo constante (`hash_equals`). Sin token válido responden `401`.
  - El token se guarda en los secretos de GitHub (`TAREAS_TOKEN` para producción y `TAREAS_TOKEN_DEV` para dev) y en las variables de entorno de Render. Solo lo reciben los procesos que lo usan.
  - Todas son idempotentes: si corren dos veces, no repiten avisos, cancelaciones ni movimientos de stock.
- **Webhook de MercadoPago** (aviso HTTP que los servidores de MercadoPago le mandan a una URL nuestra cuando cambia el estado de un pago).
  - Cualquiera podría llamar a esa URL con un falso "pago aprobado".
  - Por eso, antes de marcar un pago como aprobado, se verifica la firma del aviso y se consulta el pago directamente a la API de MercadoPago.

## Sistema Operativo
- El sistema operativo de las máquinas donde corre Render (actualizaciones, parches, firewall) lo mantiene Render.
- **Lo que nos toca a nosotros es el contenedor:**
  - se arma desde una imagen oficial de PHP y Nginx, y se vuelve a construir en cada despliegue para incluir los últimos parches;
  - solo tiene instalado lo necesario para correr Nginx y PHP.
- **Principio de mínimo privilegio** (cada programa tiene solo los permisos que necesita): dentro del contenedor, Nginx y cada uno de los cinco procesos PHP corren con su propio usuario, sin permisos de administrador (`root`).
- Cada módulo solo puede leer su propia carpeta.
- **Variables de entorno** (valores que el sistema le pasa a un programa al arrancar): los secretos de cada módulo se guardan así. Son la contraseña de MySQL, el token de servicio, las claves del JWT y la credencial de MercadoPago.
  - En Render se cargan desde su panel; en la computadora de cada integrante, desde un archivo **`.env`** (archivo de texto con esos mismos valores).
  - Nunca se suben al repositorio ni quedan dentro de la imagen del contenedor.
- Render borra el disco del contenedor en cada reinicio, así que no se guarda nada importante ahí: las imágenes subidas (mascotas, publicaciones y productos) van a la base de datos.
- **Cada proceso recibe solo los secretos que usa** (`docker/iniciar.sh` los saca con `env -u` antes de arrancarlo):
  - la **clave privada del JWT** solo la tiene Backend, que es el único que firma sesiones. Inventario y Pacientes arrancan sin ella: solo pueden verificar sesiones con la clave pública, nunca crearlas;
  - el **token entre servicios** (`INTERNAL_TOKEN`) solo lo tienen Pacientes e Inventario (ver Red).

## Motor de Base de Datos
- Una única base MySQL, en Aiven. Cada módulo se conecta con su propio usuario de MySQL:
  - con escritura (`INSERT`, `UPDATE`, `DELETE`) solo sobre sus propias tablas;
  - con `SELECT` sobre las tablas de los demás módulos, para las lecturas directas que define la arquitectura;
  - Reportes solo tiene `SELECT`;
  - ningún módulo usa el usuario administrador de Aiven.
- **Usuario `pacientes`** (Entrega 4). Los permisos están en `base/permisos/` del repo ApiGateway, un archivo por migración:
  - escribe (`SELECT`, `INSERT`, `UPDATE`) `mascota`, `turno`, `evento_sanitario`, `consulta` y `factura_consulta`. No tiene `DELETE`: una mascota se da de baja (baja lógica), un turno se cancela y una consulta o factura no se borran;
  - sobre los ítems de una consulta abierta (`item_insumo_consulta`, `item_producto_consulta`) tiene también `DELETE`, porque el veterinario puede quitar un ítem antes de finalizar;
  - solo lee `usuario` (el dueño de cada mascota), `producto` e `insumo` (el precio y el costo al agregarlos a una consulta) y `plan_sanitario`;
  - **no puede tocar el stock**: lo descuenta Inventario, cuando Pacientes se lo pide por el endpoint interno.
- La conexión entre los módulos y la base viaja por internet, así que **va siempre cifrada con SSL** (Aiven lo exige) y se verifica el certificado de Aiven.
- Si el plan gratuito lo permite, se activa el **filtro de IP** de Aiven, para que solo acepte conexiones desde las direcciones de Render.
- **Consultas parametrizadas** (los datos del usuario se pasan aparte de la sentencia SQL y nunca se interpretan como código) u ORM para evitar **inyección SQL** (meter código SQL dentro de un dato de entrada).
- **Transacciones** (varias operaciones que se guardan todas juntas o no se guarda ninguna) para lo que toca varias tablas. Por ejemplo, la consulta, sus ítems y su factura.
- **Stock** (Entrega 4):
  - **nunca queda negativo:** la columna es `INT UNSIGNED` y el descuento se hace con `UPDATE ... SET stock = stock - ? WHERE id = ? AND stock >= ?`. Si no alcanza, no se descuenta;
  - el descuento de una consulta es **todo o nada**: todos los insumos y productos se descuentan en una sola transacción. Si a uno le falta stock, no se descuenta ninguno y la consulta no se finaliza;
  - **sin descontar dos veces:** cada ítem lleva un `id_operacion`, que es único en `movimiento_inventario`. Si el mismo pedido llega de nuevo (por ejemplo, un doble clic en "Finalizar consulta"), la base rechaza el movimiento repetido y no se descuenta otra vez;
  - **bloqueo de fila** (`SELECT ... FOR UPDATE`: la fila queda reservada hasta que termina la transacción, y otro pedido sobre la misma fila espera). Se usa en la carga y el retiro de stock de insumos, y al agregar ítems a una consulta: si dos pedidos llegan al mismo tiempo, el segundo trabaja con el valor que dejó el primero, así ninguno se pisa;
  - cada movimiento de inventario es de un producto o de un insumo, nunca de los dos ni de ninguno (regla `CHECK` en la tabla).
- Como la base es única, es el único punto de falla aceptado del diseño:
  - Aiven hace copias de seguridad automáticas;
  - además, una copia propia por semana (exportada con `mysqldump`), guardada fuera de Aiven y con acceso restringido;
  - se prueba al menos una vez que se pueda restaurar;
  - Aiven apaga la base gratuita si no se usa por un tiempo y la borra si queda apagada 180 días: se vigila el mail de aviso.

## Aplicación
- Contraseñas guardadas con hash **bcrypt** (algoritmo de hash pensado para contraseñas: es lento a propósito y agrega una sal aleatoria, así que es muy costoso adivinarlas por fuerza bruta).
  - Se usa con costo 12.
  - Nunca se guardan en texto plano ni con MD5 o SHA-1.
- Registro:
  - el registro público nunca deja elegir el rol `VETERINARIO`: el veterinario se crea solo con un script de carga inicial, que se ejecuta desde la consola y toma sus datos de variables de entorno;
  - clientes y rescatistas se registran por endpoints separados, y cada uno valida solo sus propios campos. El rol lo pone el servidor según el endpoint, nunca lo manda el usuario;
  - un rescatista siempre se crea en estado `PENDIENTE`. Puede iniciar sesión en cualquier estado, pero solo publica en adopciones si está `APROBADO`;
  - si el email ya tiene una cuenta, el registro lo informa ("Ya existe una cuenta con ese email"). Esto revela que el email está registrado, pero es un límite aceptado: sin ese mensaje, la persona no entendería por qué no puede registrarse. El login, en cambio, nunca lo revela.
- Login:
  - el error es el mismo para email y para contraseña ("Email o contraseña incorrectos"), así no se revela qué emails están registrados. Una cuenta bloqueada, en cambio, responde `429` con cuánto falta (25/11): antes daba el mismo error aunque la contraseña fuera la correcta y la persona no entendía qué pasaba. Revela que esa cuenta existe solo después de 5 intentos fallidos sobre ella, un límite aceptado;
  - 5 intentos fallidos en 15 minutos bloquean el login de esa cuenta durante 15 minutos. Los 15 minutos se cuentan desde el primer fallo (columna `primer_fallo_en` de `usuario`); un login correcto reinicia el contador. Por qué se aceptó que una cuenta bloqueada responda `429`: [DECISIONES.md, sección 5](https://github.com/romeroppau/PAW--ApiGateway--TPIntegrador/blob/main/DECISIONES.md#5-cuenta-bloqueada-por-intentos-fallidos).
- Autenticación con **JWT** (JSON Web Token: un texto firmado que identifica al usuario que inició sesión; cualquiera puede leer su contenido, pero nadie puede modificarlo sin invalidar la firma).
  - Backend lo firma con su clave privada (RS256), y los otros cuatro módulos lo verifican con la clave pública.
  - Expira en 12 horas y solo lleva el `id`, el `rol` y el token CSRF (ver abajo).
  - La sesión no se renueva sola: cuando vence, el usuario vuelve a iniciar sesión.
  - Se guarda en una **cookie `HttpOnly`, `Secure` y `SameSite=Strict`**: JavaScript no puede leerla, solo viaja por HTTPS y el navegador no la manda en pedidos que vienen de otros sitios. Esto último protege contra **CSRF** (que otro sitio haga acciones en HuellaVet usando la sesión del usuario).
  - La cookie queda asociada a `huellavet.vercel.app`, porque para el navegador la API está en esa misma dirección.
  - El logout borra la cookie. Como el JWT no se guarda en el servidor, no se puede anular: un token copiado seguiría sirviendo hasta que venza. Es un límite aceptado de este diseño.
  - **Ejemplo:**
    1. La clienta Ana (id 15) inicia sesión. El pedido pasa por Vercel y por Nginx, y llega a Backend, que verifica su contraseña.
    2. Backend le devuelve un JWT firmado con su clave privada, cuyo contenido es `{"id": 15, "rol": "CLIENTE", "csrf": "<valor aleatorio>", "exp": <en 12 horas>}`. El navegador lo guarda en una cookie.
    3. Ana abre "Mis mascotas". El navegador pide `GET /api/pacientes/mascotas` y manda la cookie automáticamente.
    4. Pacientes verifica la firma con la clave pública de Backend, sin preguntarle nada a Backend. Lee que es el id 15 con rol CLIENTE y devuelve solo las mascotas de Ana.
    5. Si Ana modifica el token para decir `"id": 16`, la firma deja de coincidir y Pacientes lo rechaza.
    6. Si el proceso de Backend se cae, Pacientes puede seguir verificando el token, porque tiene la clave pública.
- Token **CSRF**, además de `SameSite=Strict`:
  - al iniciar sesión (y al registrarse, porque el registro deja la sesión iniciada), Backend genera un valor aleatorio (`random_bytes`), lo guarda dentro del JWT y también lo devuelve en el JSON de la respuesta. `GET /api/auth/yo` lo vuelve a devolver, por si la página se recarga;
  - el frontend lo guarda en memoria y lo manda en el header `X-CSRF-Token` en todo pedido `POST`, `PUT` o `DELETE`;
  - cada módulo verifica la firma del JWT y compara ese header con el valor que trae el JWT (`hash_equals`). Si no coinciden, responde `403`;
  - funciona porque otro sitio puede hacer que el navegador mande la cookie, pero no puede leer el valor del token para ponerlo en el header;
  - login y registro no llevan token: todavía no hay una sesión que proteger, y el token se genera justamente en ese momento.
- Control de acceso validado en cada módulo, no solo en el frontend:
  - **por rol:** solo el veterinario carga consultas, administra el stock, modera y aprueba rescatistas; solo un rescatista `APROBADO` publica en adopciones;
  - **por dueño:** un cliente solo ve sus mascotas, turnos, facturas y compras; un rescatista solo ve las postulaciones de sus publicaciones.
  - **Entrega 4, lo implementado:**
    - mascotas: el cliente da de alta, edita y da de baja solo las suyas. El dueño sale siempre del JWT, nunca del pedido. Si un cliente pide la mascota de otro, recibe `404` (no `403`), igual que si no existiera, para no revelar que existe. Lo mismo vale para el calendario sanitario;
    - turnos: solo el veterinario los crea, los cancela y los marca ausentes, siempre con token CSRF. El veterinario del turno sale de la sesión. El cliente solo ve los turnos de sus mascotas;
    - consultas: solo el veterinario las atiende, les agrega ítems y las finaliza, con token CSRF;
    - insumos: todas sus rutas son solo del veterinario (no tienen rutas públicas en `/api/tienda/`), y las que cambian datos piden token CSRF.
- La sesión, la cookie (`HttpOnly`, `Secure`, `SameSite=Strict`), el token CSRF y el hash de las contraseñas siguen igual que en la Entrega 3: todos los módulos nuevos usan las mismas funciones de `comun/` (`Auth::requerirRol` y `Auth::verificarCsrf`).
- Validación de entradas en el servidor:
  - tipo, largo y rango de cada campo, y rechazo de los datos inválidos;
  - las imágenes solo pueden ser JPG, PNG o WEBP, de hasta 1 MB, y se guardan en la base;
  - los precios y totales siempre los calcula el servidor;
  - el **estado de un insumo** (disponible o en falta) lo calcula el servidor a partir del stock: el usuario nunca lo manda;
  - en una consulta, la cantidad de un mismo insumo o producto tiene un tope de 100.000 **en total**, sumando todas las veces que se agregó.
- Sanitización de salidas para prevenir **XSS** (que un usuario cargue código JavaScript en un texto y se ejecute en el navegador de otro):
  - el contenido escrito por usuarios (publicaciones, reseñas, postulaciones) se muestra escapado, nunca como HTML;
  - las respuestas no incluyen campos internos, como el hash de la contraseña o datos de contacto de otros usuarios;
  - los errores no muestran el stack trace ni el SQL.
- Llamadas internas:
  - cada una lleva un `idOperacion` único. Si el mismo pedido llega dos veces (un reintento del usuario o un aviso repetido de MercadoPago), el destino lo aplica una sola vez: no descuenta stock dos veces ni deja dos veces el mismo aviso;
  - el cuerpo se valida igual que en un endpoint público;
  - el timeout es corto (de 3 a 10 segundos, según la llamada): un módulo caído no deja colgado al usuario.
- Registro de auditoría:
  - accesos y modificaciones a fichas médicas;
  - acciones del veterinario: aprobar rescatistas, moderar, completar adopciones y ajustar stock;
  - logins fallidos y llamadas internas rechazadas;
  - nunca se registran contraseñas, tokens ni datos de pago.

## Ciclo de vida del software
- **Diseño:** decisiones de arquitectura descritas arriba: el API Gateway (Nginx) como única puerta a los módulos, tokens de servicio entre módulos, un usuario de MySQL por módulo e `idOperacion` único en cada llamada interna.
- **Desarrollo:**
  - revisión de dependencias de terceros con `composer audit` (comando de PHP que compara las librerías del proyecto con una base de vulnerabilidades conocidas);
  - los secretos van en el `.env` de cada integrante y en las variables de entorno de Render, siempre fuera del repositorio, y hay un `.env.example` en el repo;
  - secretos distintos para desarrollo y para producción.
- **Testing:**
  - pruebas de control de acceso por rol y por dueño;
  - pruebas de inyección SQL y XSS;
  - pruebas de las llamadas internas sin token, con un token inválido y con un módulo sin permiso.
  - **Entrega 4, lo implementado:** pruebas automáticas que corre **GitHub Actions** en cada push y pull request:
    - **PHPUnit** en Backend, Inventario y Pacientes (por ejemplo: el JWT, los validadores, el cálculo de la factura y el calendario sanitario);
    - **pruebas de punta a punta** (`pruebas/` del repo ApiGateway): levantan el sistema completo en Docker con una base de prueba y hacen pedidos con `curl`. Prueban, entre otras cosas, el `401` sin sesión, el `403` con otro rol o sin token CSRF, el `404` de la mascota de otro cliente, el stock insuficiente y el tope por ítem;
    - en el frontend, el **validador del W3C** sobre todas las páginas y pruebas en el navegador (Playwright);
    - si alguna falla, el pull request no se puede mergear.
- **Despliegue:**
  - HTTPS de Vercel y Render;
  - módulos solo accesibles a través del API Gateway (Nginx);
  - conexión cifrada con la base;
  - **hardening del contenedor** (reducir lo que se puede atacar: imagen oficial y actualizada, solo los programas necesarios, cada programa con un usuario sin privilegios y un único puerto expuesto).
  - **Entrega 4, lo implementado:**
    - ramas **`dev` y `main` protegidas** en los siete repositorios: nada entra sin pull request y con las pruebas en verde. `main` es producción y solo recibe cambios desde `dev`;
    - **entorno de desarrollo separado** (Render, Vercel y una base de Aiven propios), con secretos distintos a los de producción: una sesión de dev no sirve en producción. Todo se prueba ahí antes de pasar a `main`;
    - los **datos de prueba** (`base/semillas/` del repo ApiGateway: cuentas, productos, insumos y turnos) se cargan solo en local, en las pruebas automáticas y en dev. El comando que los carga se niega a correr si la variable `ENTORNO` no es `local`, `dev` o `ci`.
- **Mantenimiento:**
  - actualización de dependencias;
  - monitoreo de logs desde el panel de Render, en especial los logins fallidos y los rechazos de llamadas internas;
  - control de las copias de seguridad;
  - si un secreto se filtra, se cambia en el momento.
