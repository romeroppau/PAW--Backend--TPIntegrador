<?php

// Los clientes, para la veterinaria (Entrega 5): la lista con buscador (Panel → Mis pacientes →
// Clientes) y la ficha de cada uno, a la que se llega también desde el nombre del dueño en Mascotas y
// en la Agenda. Cada uno cambia sus datos desde "Mis datos". La veterinaria solo da de alta un cliente en una
// urgencia, sin activar (crear(); DECISIONES.md, sección 2).
// Contrato: docs/api/contrato.md, sección "Clientes".
class ClientesControlador
{
    private const POR_PAGINA = 20;
    private const BUSCAR_MAXIMO = 100;

    // GET /api/clientes?buscar=ana&pagina=1
    public static function listar(): void
    {
        Auth::requerirRol(['VETERINARIO']);

        $buscar = is_string($_GET['buscar'] ?? null) ? mb_substr(trim($_GET['buscar']), 0, self::BUSCAR_MAXIMO) : '';
        $pagina = $_GET['pagina'] ?? '1';
        if (!is_string($pagina) || !preg_match('/^[1-9]\d{0,5}$/', $pagina)) {
            Response::error('Datos inválidos', 400, ['pagina' => 'Tiene que ser un número entero desde 1']);
            return;
        }

        [$clientes, $hayMas] = (new UsuarioRepositorio(Database::conectar()))
            ->listarClientes($buscar, (int) $pagina, self::POR_PAGINA);

        Response::json([
            'datos' => $clientes,
            'pagina' => (int) $pagina,
            'por_pagina' => self::POR_PAGINA,
            'hay_mas' => $hayMas,
        ], 200);
    }

    // POST /api/clientes   { "nombre", "email", "telefono" }   (veterinaria, con CSRF)
    // El dueño de una mascota que llega por una urgencia y no tiene cuenta: queda sin activar (no puede
    // iniciar sesión) hasta que se registra con el mismo mail y el mismo teléfono. Si el mail ya tiene
    // cuenta, 409 con su id: la urgencia usa esa cuenta, nunca se crea otra.
    public static function crear(): void
    {
        $sesion = Auth::requerirRol(['VETERINARIO']);
        Auth::verificarCsrf($sesion);

        [$limpios, $errores] = ValidadorRegistro::clienteSinActivar(Request::json());
        if ($errores !== []) {
            Response::json(['error' => 'Datos inválidos', 'campos' => $errores], 400);
            return;
        }

        $usuarios = new UsuarioRepositorio(Database::conectar());
        $existente = $usuarios->buscarPorEmail($limpios['email']);
        if ($existente !== null) {
            Response::json([
                'error' => 'Ya hay una cuenta con ese mail: se usa esa',
                'cliente' => $usuarios->cuenta($existente->getId()),
            ], 409);
            return;
        }

        try {
            $id = $usuarios->insertarClienteSinActivar($limpios['nombre'], $limpios['email'], $limpios['telefono']);
        } catch (PDOException $error) {
            if ((string) $error->getCode() === '23000') {   // el mismo mail, en el mismo instante
                Response::json(['error' => 'Ya hay una cuenta con ese mail: se usa esa', 'cliente' => null], 409);
                return;
            }
            throw $error;
        }

        Response::json($usuarios->cuenta($id), 201);
    }

    // GET /api/clientes/{id}
    // La ficha de un dueño de mascotas: un cliente o un rescatista (los rescatistas también tienen
    // mascotas a cargo). De otra veterinaria, o de un id que no existe: 404.
    public static function ver(array $parametros): void
    {
        Auth::requerirRol(['VETERINARIO']);

        $id = $parametros['id'] ?? '';
        $cuenta = is_string($id) && ctype_digit($id)
            ? (new UsuarioRepositorio(Database::conectar()))->cuenta((int) $id)
            : null;

        if ($cuenta === null || !in_array($cuenta['rol'], ['CLIENTE', 'RESCATISTA'], true)) {
            Response::error('Cliente no encontrado', 404);
            return;
        }

        Response::json($cuenta, 200);
    }
}
