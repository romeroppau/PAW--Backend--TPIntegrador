<?php

// Patrón repositorio: esta es la ÚNICA clase que escribe SQL sobre la tabla usuario.
// El resto del código le pide cosas ("buscá este email", "creá este cliente") sin saber nada de tablas.
// - Si cambia la tabla, se toca solo este archivo.
// - Todas las consultas son parametrizadas: los datos van separados del SQL, con "?",
//   y así se evita la inyección SQL (SEGURIDAD.md).
// - Convierte cada fila en un objeto Cliente, Veterinario o Rescatista, según la columna rol.
// - También maneja el bloqueo por intentos fallidos (intentos_fallidos, primer_fallo_en, bloqueado_hasta),
//   que está en el DER pero no en las clases del UML: es un dato de seguridad del acceso, no del usuario.
class UsuarioRepositorio
{
    // Recibe la conexión a la base (un objeto PDO). En la aplicación se le pasa Database::conectar() de comun/.
    // Recibirla de afuera, en vez de conectarse sola, permite usar otra base en las pruebas.
    public function __construct(private PDO $db)
    {
    }

    // Devuelve el usuario con ese email, o null si no existe. La usan el login, el registro y el script.
    public function buscarPorEmail(string $email): Cliente|Veterinario|Rescatista|null
    {
        $consulta = $this->db->prepare(
            'SELECT id, nombre, email, password_hash, telefono, rol, organizacion, estado_validacion
             FROM usuario WHERE email = ?'
        );
        $consulta->execute([$email]);

        return $this->crearDesdeFila($consulta->fetch());
    }

    // Devuelve el usuario con ese id, o null. La usa /yo, con el id que viene en el JWT.
    public function buscarPorId(int $id): Cliente|Veterinario|Rescatista|null
    {
        $consulta = $this->db->prepare(
            'SELECT id, nombre, email, password_hash, telefono, rol, organizacion, estado_validacion
             FROM usuario WHERE id = ?'
        );
        $consulta->execute([$id]);

        return $this->crearDesdeFila($consulta->fetch());
    }

    // Las tres funciones de alta reciben el hash de la contraseña, nunca la contraseña.
    // El rol lo pone esta clase según la función, nunca lo elige el usuario.
    // Devuelven el id que MySQL le asignó a la fila nueva (AUTO_INCREMENT).
    // Si el email ya existe, MySQL rechaza el INSERT por el UNIQUE y PDO lanza una PDOException
    // con código 23000: el endpoint de registro la atrapa y responde 409.

    public function insertarCliente(string $nombre, string $email, string $passwordHash, string $telefono): int
    {
        $consulta = $this->db->prepare(
            "INSERT INTO usuario (nombre, email, password_hash, telefono, rol)
             VALUES (?, ?, ?, ?, 'CLIENTE')"
        );
        $consulta->execute([$nombre, $email, $passwordHash, $telefono]);

        return (int) $this->db->lastInsertId();
    }

    // El rescatista siempre empieza en PENDIENTE.
    // Un cliente que carga la veterinaria en una urgencia (DECISIONES.md, sección 2): sin contraseña (vacía:
    // ninguna contraseña coincide, así que con esta cuenta no se puede iniciar sesión) hasta que se registra
    // con el mismo mail y el mismo teléfono.
    public function insertarClienteSinActivar(string $nombre, string $email, string $telefono): int
    {
        $this->db->prepare("INSERT INTO usuario (nombre, email, password_hash, telefono, rol) VALUES (?, ?, '', ?, 'CLIENTE')")
            ->execute([$nombre, $email, $telefono]);

        return (int) $this->db->lastInsertId();
    }

    // El cliente sin activar con ese mail: ['id', 'telefono'], o null si no hay (o ya está activado).
    public function clienteSinActivar(string $email): ?array
    {
        $consulta = $this->db->prepare("SELECT id, telefono FROM usuario WHERE email = ? AND rol = 'CLIENTE' AND password_hash = ''");
        $consulta->execute([$email]);
        $fila = $consulta->fetch();

        return $fila === false ? null : ['id' => (int) $fila['id'], 'telefono' => (string) $fila['telefono']];
    }

    // Activa la cuenta sin activar: el nombre que eligió el cliente y su contraseña. Devuelve el id, o
    // lanza una excepción si ya no estaba sin activar (dos registros a la vez).
    public function activarCliente(int $id, string $nombre, string $passwordHash): int
    {
        $consulta = $this->db->prepare("UPDATE usuario SET nombre = ?, password_hash = ? WHERE id = ? AND password_hash = ''");
        $consulta->execute([$nombre, $passwordHash, $id]);
        if ($consulta->rowCount() !== 1) {
            throw new RuntimeException("La cuenta $id ya estaba activada");
        }

        return $id;
    }

    public function insertarRescatista(
        string $nombre,
        string $email,
        string $passwordHash,
        string $telefono,
        ?string $organizacion
    ): int {
        $consulta = $this->db->prepare(
            "INSERT INTO usuario (nombre, email, password_hash, telefono, organizacion, rol, estado_validacion)
             VALUES (?, ?, ?, ?, ?, 'RESCATISTA', 'PENDIENTE')"
        );
        $consulta->execute([$nombre, $email, $passwordHash, $telefono, $organizacion]);

        return (int) $this->db->lastInsertId();
    }

    // Solo lo usa el script de carga del veterinario. El veterinario no tiene teléfono.
    public function insertarVeterinario(string $nombre, string $email, string $passwordHash): int
    {
        $consulta = $this->db->prepare(
            "INSERT INTO usuario (nombre, email, password_hash, rol)
             VALUES (?, ?, ?, 'VETERINARIO')"
        );
        $consulta->execute([$nombre, $email, $passwordHash]);

        return (int) $this->db->lastInsertId();
    }

    // ---------- Validación de rescatistas (Entrega 5) ----------

    // Las columnas de un rescatista para la veterinaria: también cuándo y por qué se lo validó
    // (migración 022). Solo las usan las listas y el perfil, así el login no depende de esa migración.
    private const COLUMNAS_RESCATISTA = 'id, nombre, email, password_hash, telefono, rol, organizacion,
        estado_validacion, motivo_rechazo, validado_en';

    // Los rescatistas en ese estado (o todos, con null). Hasta 100.
    //   - $buscar: parte del nombre, el email o la organización.
    //   - $desde / $hasta (AAAA-MM-DD, inclusive): el día en que se los aprobó o rechazó (los
    //     validados antes de la migración 022 no tienen fecha y no entran si se filtra por fecha).
    // Los pendientes (y todos juntos), por id: los más viejos primero, que son los que esperan hace más.
    // Los aprobados y los rechazados, los validados más recientemente primero.
    public function listarRescatistas(?string $estado, ?string $buscar = null, ?string $desde = null, ?string $hasta = null): array
    {
        $sql = 'SELECT ' . self::COLUMNAS_RESCATISTA . " FROM usuario WHERE rol = 'RESCATISTA'";
        $valores = [];

        if ($estado !== null) {
            $sql .= ' AND estado_validacion = ?';
            $valores[] = $estado;
        }

        if ($buscar !== null && $buscar !== '') {
            // Los comodines de LIKE que escriba la veterinaria se buscan como texto.
            $patron = '%' . addcslashes($buscar, '%_\\') . '%';
            $sql .= ' AND (nombre LIKE ? OR email LIKE ? OR organizacion LIKE ?)';
            array_push($valores, $patron, $patron, $patron);
        }

        if ($desde !== null) {
            $sql .= ' AND validado_en >= ?';
            $valores[] = $desde . ' 00:00:00';
        }

        if ($hasta !== null) {
            $sql .= ' AND validado_en < ? + INTERVAL 1 DAY';
            $valores[] = $hasta;
        }

        $orden = $estado === null || $estado === 'PENDIENTE' ? 'id' : 'validado_en IS NULL, validado_en DESC, id DESC';
        $consulta = $this->db->prepare($sql . " ORDER BY $orden LIMIT 100");
        $consulta->execute($valores);

        return array_map(fn (array $fila) => $this->crearDesdeFila($fila), $consulta->fetchAll());
    }

    // El rescatista con ese id, con su validación (para su perfil). null si no hay un rescatista así.
    public function buscarRescatista(int $id): ?Rescatista
    {
        $consulta = $this->db->prepare(
            'SELECT ' . self::COLUMNAS_RESCATISTA . " FROM usuario WHERE id = ? AND rol = 'RESCATISTA'"
        );
        $consulta->execute([$id]);

        return $this->crearDesdeFila($consulta->fetch());
    }

    // Aprueba o rechaza a un rescatista PENDIENTE. Guarda la fecha y hora (de Argentina, la de PHP),
    // la veterinaria que lo decidió y, al rechazar, el motivo. Devuelve:
    //   'OK'          si se cambió el estado;
    //   'NO_EXISTE'   si no hay un rescatista con ese id;
    //   'YA_VALIDADO' si ya estaba aprobado o rechazado (no se cambia: la decisión es una sola).
    // La condición "sigue PENDIENTE" va en el mismo UPDATE: si dos veterinarios validan a la vez,
    // solo uno cambia la fila y el otro recibe YA_VALIDADO.
    public function validarRescatista(int $id, string $estado, ?string $motivo = null, ?int $veterinarioId = null): string
    {
        if (!in_array($estado, ['APROBADO', 'RECHAZADO'], true)) {
            throw new InvalidArgumentException("Estado de validación inválido: $estado");
        }

        if (($estado === 'RECHAZADO') !== ($motivo !== null)) {
            throw new InvalidArgumentException('El motivo va solo (y siempre) al rechazar');
        }

        $consulta = $this->db->prepare(
            "UPDATE usuario SET estado_validacion = ?, motivo_rechazo = ?, validado_en = ?, validado_por = ?
             WHERE id = ? AND rol = 'RESCATISTA' AND estado_validacion = 'PENDIENTE'"
        );
        $consulta->execute([$estado, $motivo, date('Y-m-d H:i:s'), $veterinarioId, $id]);

        if ($consulta->rowCount() === 1) {
            return 'OK';
        }

        return $this->buscarPorId($id) instanceof Rescatista ? 'YA_VALIDADO' : 'NO_EXISTE';
    }

    // ---------- Bloqueo por intentos fallidos ----------
    // Regla (SEGURIDAD.md): 5 intentos fallidos en 15 minutos, contados desde el primer fallo,
    // bloquean la cuenta 15 minutos. Un login correcto reinicia el contador.
    // Todas las fechas las calcula MySQL con NOW(), así todas las comparaciones usan el mismo reloj.

    // ¿La cuenta está bloqueada en este momento?
    public function estaBloqueado(int $id): bool
    {
        $consulta = $this->db->prepare(
            'SELECT COUNT(*) FROM usuario WHERE id = ? AND bloqueado_hasta > NOW()'
        );
        $consulta->execute([$id]);

        return (int) $consulta->fetchColumn() > 0;
    }

    // Cuántos segundos le faltan al bloqueo (0 si no está bloqueada). Para avisarle a la persona
    // cuánto esperar (25/11).
    public function segundosDeBloqueo(int $id): int
    {
        $consulta = $this->db->prepare(
            'SELECT GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), bloqueado_hasta)) FROM usuario WHERE id = ?'
        );
        $consulta->execute([$id]);

        return (int) $consulta->fetchColumn();
    }

    // Registra un login fallido. Se hace en dos pasos:
    // 1) Si no había fallos, o el primero fue hace más de 15 minutos, empieza una serie nueva
    //    (intentos = 1, primer_fallo_en = ahora). Si no, suma 1 al contador.
    // 2) Si el contador llegó a 5, bloquea 15 minutos y deja el contador en cero.
    public function registrarFalloDeLogin(int $id): void
    {
        $serieNueva = 'primer_fallo_en IS NULL OR primer_fallo_en < NOW() - INTERVAL 15 MINUTE';

        $consulta = $this->db->prepare(
            "UPDATE usuario SET
                 intentos_fallidos = IF($serieNueva, 1, intentos_fallidos + 1),
                 primer_fallo_en = IF($serieNueva, NOW(), primer_fallo_en)
             WHERE id = ?"
        );
        $consulta->execute([$id]);

        $consulta = $this->db->prepare(
            'UPDATE usuario SET
                 bloqueado_hasta = NOW() + INTERVAL 15 MINUTE,
                 intentos_fallidos = 0,
                 primer_fallo_en = NULL
             WHERE id = ? AND intentos_fallidos >= 5'
        );
        $consulta->execute([$id]);
    }

    // Login correcto: borra los fallos y el bloqueo.
    public function reiniciarFallos(int $id): void
    {
        $consulta = $this->db->prepare(
            'UPDATE usuario SET intentos_fallidos = 0, primer_fallo_en = NULL, bloqueado_hasta = NULL
             WHERE id = ?'
        );
        $consulta->execute([$id]);
    }

    // ---------- Mis datos y clientes ----------

    // Los datos de una cuenta para mostrar (nunca el hash de la contraseña), o null si no existe.
    // Los usan "Mis datos" (la propia cuenta) y la ficha del cliente que ve la veterinaria.
    public function cuenta(int $id): ?array
    {
        $consulta = $this->db->prepare(
            "SELECT id, nombre, email, telefono, rol, organizacion, password_hash = '' AS sin_activar FROM usuario WHERE id = ?"
        );
        $consulta->execute([$id]);
        $fila = $consulta->fetch();

        return $fila === false ? null : self::datosDeCuenta($fila);
    }

    // Guarda lo que cada uno puede cambiar de su cuenta. La organización solo se toca si
    // $conOrganizacion (rescatista); el email y el rol no se cambian nunca desde acá.
    public function actualizarDatos(int $id, string $nombre, ?string $telefono, ?string $organizacion, bool $conOrganizacion): void
    {
        if ($conOrganizacion) {
            $this->db->prepare('UPDATE usuario SET nombre = ?, telefono = ?, organizacion = ? WHERE id = ?')
                ->execute([$nombre, $telefono, $organizacion, $id]);
        } else {
            $this->db->prepare('UPDATE usuario SET nombre = ?, telefono = ? WHERE id = ?')
                ->execute([$nombre, $telefono, $id]);
        }
    }

    // Guarda la contraseña nueva (ya hasheada: nunca la contraseña en limpio).
    // El teléfono nuevo, ya verificado por WhatsApp (VerificacionControlador::confirmarCambio).
    public function cambiarTelefono(int $id, string $telefono): void
    {
        $this->db->prepare('UPDATE usuario SET telefono = ? WHERE id = ?')->execute([$telefono, $id]);
    }

    public function actualizarPassword(int $id, string $passwordHash): void
    {
        $this->db->prepare('UPDATE usuario SET password_hash = ? WHERE id = ?')->execute([$passwordHash, $id]);
    }

    // Los clientes (rol CLIENTE) para la veterinaria, por nombre, de a $porPagina. Con $buscar, los que
    // coinciden por nombre, email o teléfono (cualquier parte). Devuelve [clientes, hayMas].
    public function listarClientes(string $buscar, int $pagina, int $porPagina): array
    {
        $sql = "SELECT id, nombre, email, telefono, rol, organizacion, password_hash = '' AS sin_activar FROM usuario WHERE rol = 'CLIENTE'";
        $valores = [];

        if ($buscar !== '') {
            // Se escapan % y _ para que se busquen como letras, no como comodines.
            $patron = '%' . addcslashes($buscar, '%_\\') . '%';
            $sql .= ' AND (nombre LIKE ? OR email LIKE ? OR telefono LIKE ?)';
            array_push($valores, $patron, $patron, $patron);
        }

        $sql .= ' ORDER BY nombre, id LIMIT ' . ($porPagina + 1) . ' OFFSET ' . (($pagina - 1) * $porPagina);
        $consulta = $this->db->prepare($sql);
        $consulta->execute($valores);
        $filas = array_map([self::class, 'datosDeCuenta'], $consulta->fetchAll());

        return [array_slice($filas, 0, $porPagina), count($filas) > $porPagina];
    }

    // Una fila como la ven "Mis datos" y la veterinaria. La organización, solo la del rescatista.
    private static function datosDeCuenta(array $fila): array
    {
        return [
            'id' => (int) $fila['id'],
            'nombre' => $fila['nombre'],
            'email' => $fila['email'],
            'telefono' => $fila['telefono'] === null || $fila['telefono'] === '' ? null : $fila['telefono'],
            'rol' => $fila['rol'],
            'organizacion' => $fila['rol'] === 'RESCATISTA' ? $fila['organizacion'] : null,
            // La cargó la veterinaria en una urgencia y el cliente todavía no se registró (DECISIONES.md, 2).
            'sin_activar' => (bool) ($fila['sin_activar'] ?? false),
        ];
    }

    // Convierte una fila de la tabla en el objeto que corresponde según la columna rol.
    // Si la consulta no encontró nada, fetch() devuelve false y acá se devuelve null.
    // "match" es como un switch: según el valor de rol, crea una clase u otra.
    private function crearDesdeFila(array|false $fila): Cliente|Veterinario|Rescatista|null
    {
        if ($fila === false) {
            return null;
        }

        return match ($fila['rol']) {
            'CLIENTE' => new Cliente(
                (int) $fila['id'],
                $fila['nombre'],
                $fila['email'],
                $fila['password_hash'],
                (string) $fila['telefono']
            ),
            'VETERINARIO' => new Veterinario(
                (int) $fila['id'],
                $fila['nombre'],
                $fila['email'],
                $fila['password_hash']
            ),
            'RESCATISTA' => new Rescatista(
                (int) $fila['id'],
                $fila['nombre'],
                $fila['email'],
                $fila['password_hash'],
                (string) $fila['telefono'],
                $fila['organizacion'],
                $fila['estado_validacion'],
                $fila['motivo_rechazo'] ?? null,
                $fila['validado_en'] ?? null
            ),
        };
    }
}
