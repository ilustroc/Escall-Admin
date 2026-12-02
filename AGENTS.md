# AGENTS.md — Reglas de desarrollo

## Eficiencia de contexto

- Leer únicamente los archivos relacionados con la tarea solicitada.
- Utilizar búsquedas específicas antes de explorar directorios completos.
- No analizar nuevamente todo el repositorio en cada solicitud.
- Excluir vendor, node_modules, archivos compilados y logs extensos de búsquedas generales.
- No releer archivos sin cambios cuando su contenido ya sea conocido.
- No repetir explicaciones, planes ni resúmenes innecesarios.
- Consultar documentación externa únicamente cuando sea necesario.

## Ejecución de tareas

- Realizar cambios pequeños y verificables.
- Reutilizar las implementaciones existentes.
- No introducir refactorizaciones ajenas al alcance.
- Ejecutar primero las pruebas específicas del componente modificado.
- Ejecutar la suite completa únicamente cuando se solicite o antes de cerrar una versión.
- Aplicar límites de tiempo a comandos potencialmente bloqueantes.
- Si un comando falla repetidamente, diagnosticar la causa antes de reintentarlo.
- No ejecutar indefinidamente la misma prueba.
- Evitar agentes paralelos y auditorías completas cuando una tarea puntual sea suficiente.

## Continuidad entre asistentes

Consultar docs/AI_HANDOFF.md al comenzar una tarea pendiente.

Actualizar este archivo al completar cada etapa con:

- Objetivo actual.
- Archivos modificados.
- Última prueba ejecutada.
- Resultado real de la prueba.
- Error pendiente.
- Siguiente acción concreta.

Mantener este documento resumido y actualizado. No convertirlo en un historial ilimitado.

## Seguridad

- No ejecutar acciones destructivas sin autorización.
- No modificar producción automáticamente.
- No exponer credenciales.
- No modificar módulos fuera del alcance solicitado.
- No ejecutar git reset --hard, git clean -fd ni descartar cambios de otros agentes.
- No realizar commit, push ni despliegue sin autorización explícita.
- No afirmar que una prueba fue aprobada si no se ejecutó.

## Cierre de tareas

Finalizar cuando se cumplan los criterios de aceptación solicitados.

Entregar un resumen breve de cambios, pruebas, errores pendientes y siguiente acción.

No iniciar auditorías adicionales después de completar el objetivo.