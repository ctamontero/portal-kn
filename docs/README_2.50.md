# Portal KN 2.50.0 · Perfil de reclutamiento

## Qué hace
Cada perfil de puesto puede tener su **perfil de reclutamiento**: el anuncio de la vacante y todo lo que usa quien contrata
(requisitos del candidato, beneficios, condiciones, proceso de selección, reglas del curso previo, etapas hasta quedar fijo,
preguntas de entrevista y notas internas).

## Cómo cargarlo
1. Personal → **Perfiles de puesto** → abrir el puesto (por ejemplo, Técnico Junior).
2. Al final, **Perfil de reclutamiento** → elegir el archivo `.json` → **Cargar**.
3. Si el portal avisa «Falta completar antes de publicar», corrija esos datos en el archivo (o descárguelo con **Descargar JSON**)
   y vuelva a cargarlo.
4. **📣 Anuncio de la vacante**: imprimir, guardar en PDF o copiar el texto para WhatsApp y redes.

## Quién ve qué
| Quién | Perfil de reclutamiento | Notas internas | Cargar o quitar |
|---|---|---|---|
| Gerente, Recursos humanos | Sí | Sí | Sí |
| Encargado (Supervisor) | Sí | No | No |
| El empleado («Mi puesto») | No | No | No |

## Formato del archivo
```json
{"format": "kn-job-recruitment", "position": "CÓDIGO (opcional)", "recruitment": {
  "title": "", "ad": {"headline": "", "intro": "", "highlight": "", "what": "", "looking_for": [], "offer": [], "how_to_apply": "", "footer": ""},
  "summary": [{"label": "", "value": ""}], "candidate": [{"aspect": "", "required": "", "desirable": ""}],
  "benefits": [{"name": "", "detail": ""}], "conditions": [{"name": "", "detail": ""}],
  "process": [{"step": "", "what": "", "who": "", "looks_for": ""}],
  "course": {"intro": "", "rules": [{"title": "", "detail": ""}]}, "interview_questions": [],
  "path": [{"stage": "", "relation": "", "does": ""}], "internal_notes": [{"title": "", "detail": ""}], "source": ""}}
```
Si trae «position» y no coincide con el puesto, el portal lo rechaza salvo que se marque «cargarlo aquí de todos modos».
