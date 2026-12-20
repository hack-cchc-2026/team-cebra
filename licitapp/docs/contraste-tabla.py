"""Recalcula la tabla de pares verificados: python3 docs/contraste-tabla.py.
Los pares vienen de estilos calculados y reglas CSS; no sustituye la lectura DOM.
"""
from pathlib import Path
import json

def rgb(c):
    return c if isinstance(c, list) else [int(c[i:i+2], 16) for i in (1, 3, 5)]

def luminance(c):
    linear = [v/12.92 if v <= .04045 else ((v+.055)/1.055)**2.4 for v in [x/255 for x in rgb(c)]]
    return sum(v*w for v, w in zip(linear, [.2126, .7152, .0722]))

def ratio(a, b):
    a, b = sorted([luminance(a), luminance(b)])
    return (b+.05)/(a+.05)

def composite(a, b, alpha):
    return [x*alpha+y*(1-alpha) for x,y in zip(rgb(a),rgb(b))]

def fmt(c):
    return c.upper() if isinstance(c,str) else ('≈ #' + ''.join(f'{round(x):02X}' for x in c))

# componente, antes fg/bg, después fg/bg, umbral, acción
rows = [
 ('Barra superior, texto blanco','#ffffff','#0067d8','#ffffff','#0067d8',4.5,'Sin cambio'),
 ('Buscador superior, texto','#ffffff',composite('#ffffff','#0067d8',.1),'#ffffff','#0055b3',4.5,'Fondo sólido más oscuro'),
 ('Buscador, placeholder','#d6eaff',composite('#ffffff','#0067d8',.1),'#ffffff','#0055b3',4.5,'Texto blanco y fondo oscuro'),
 ('Buscador, atajo kbd','#e5f2ff',composite('#ffffff','#0067d8',.1),'#ffffff','#0055b3',4.5,'Texto blanco y fondo oscuro'),
 ('Buscador hover, placeholder','#d6eaff',composite('#ffffff','#0067d8',.16),'#ffffff','#004a9c',4.5,'Hover oscurecido'),
 ('Buscador foco, placeholder','#5b6d80','#ffffff','#5b6d80','#ffffff',4.5,'Sin cambio'),
 ('Buscador, borde exterior',composite('#ffffff','#0067d8',.14),'#0067d8','#ffffff','#0067d8',3,'Borde blanco opaco'),
 ('Administración, botón hover','#ffffff',composite('#ffffff','#0067d8',.12),'#ffffff','#0055b3',4.5,'Hover sólido oscuro'),
 ('Menú lateral, texto','#4f607c','#ffffff','#4f607c','#ffffff',4.5,'Sin cambio'),
 ('Menú lateral, activo (peor extremo)','#2475cc','#eaf3fd','#0055b3','#eaf3fd',4.5,'Texto de marca oscuro'),
 ('Menú, contador activo','#ffffff','#388fed','#ffffff','#0067d8',4.5,'Azul primario en fondo'),
 ('Menú, contador inactivo','#5f708e','#edf2f8','#52677b','#edf2f8',4.5,'Neutro más oscuro'),
 ('Menú, flecha desplegable','#8b9ab1','#ffffff','#78869f','#ffffff',3,'Icono oscurecido'),
 ('Menú, acento activo','#e64101','#eaf3fd','#e64101','#eaf3fd',3,'Sin cambio; indicador, no texto'),
 ('Botón primario, extremo claro','#ffffff','#0067d8','#ffffff','#0067d8',4.5,'Sin cambio'),
 ('Botón primario hover','#ffffff','#0055b3','#ffffff','#0055b3',4.5,'Sin cambio'),
 ('Botón secundario de contorno','#0067d8','#ffffff','#0055b3','#ffffff',4.5,'Texto oscurecido para también cubrir presionado'),
 ('Secundario presionado sobre lienzo','#0067d8',composite('#0067d8','#f5faff',.12),'#0055b3',composite('#0067d8','#f5faff',.12),4.5,'Texto oscurecido'),
 ('Botón tonal, texto','#003a7a','#d9eafc','#003a7a','#d9eafc',4.5,'Sin cambio; agregado borde de marca para identificar control'),
 ('Botón tonal, borde exterior','#d9eafc','#ffffff','#0067d8','#ffffff',3,'Antes borde transparente; añadido contorno'),
 ('Enlaces sobre blanco','#0067d8','#ffffff','#0067d8','#ffffff',4.5,'Sin cambio'),
 ('Enlaces sobre lienzo','#0067d8','#f5faff','#0067d8','#f5faff',4.5,'Sin cambio'),
 ('Chip de afinidad','#003a7a','#d9eafc','#003a7a','#d9eafc',4.5,'Sin cambio'),
 ('Badge neutro de resultados','#52677b','#eef2f7','#52677b','#eef2f7',4.5,'Sin cambio'),
 ('Badge naranja','#b83400','#fff0e8','#b83400','#fff0e8',4.5,'Ya usa naranja oscuro'),
 ('Badge tipo de oportunidad','#0055b3','#eaf3fd','#0055b3','#eaf3fd',4.5,'Sin cambio'),
 ('Métrica, cifra oscura','#1a2b42','#ffffff','#1a2b42','#ffffff',3,'Sin cambio'),
 ('Métrica, descripción','#52677b','#ffffff','#52677b','#ffffff',4.5,'Sin cambio'),
 ('Métrica destacada, cifra y texto (peor extremo)','#ffffff','#0067d8','#ffffff','#0067d8',4.5,'Se conserva fondo azul también en hover'),
 ('Acento naranja si se usa como texto normal','#e64101','#ffffff','#b83400','#ffffff',4.5,'Usar --acento-texto; original solo decoración/grande'),
 ('Celeste si se usa como texto normal','#019cec','#ffffff','#0076b3','#ffffff',4.5,'Usar --secundario-tinta; original solo decoración'),
 ('Gráficos celestes sobre pista','#019cec','#edf3f9','#0076b3','#edf3f9',3,'Líneas, puntos y barras oscurecidos'),
 ('Borde activo de campo/pestaña','#9cc4f0','#ffffff','#0067d8','#ffffff',3,'--borde-marca oscurecido'),
 ('Campos de configuración/agente, borde','#ced7e0','#ffffff','#78869f','#ffffff',3,'--control-borde'),
 ('Filtros, borde','#d5e0eb','#ffffff','#78869f','#ffffff',3,'--control-borde'),
 ('Login, texto ingresado','#14304e','#f9fbfe','#14304e','#f9fbfe',4.5,'Sin cambio'),
 ('Login, placeholder','#8390a7','#f9fbfe','#52677b','#f9fbfe',4.5,'Texto secundario oscuro'),
 ('Login, borde de campo','#dce5ef','#f9fbfe','#78869f','#f9fbfe',3,'Borde oscurecido'),
 ('Login, Mostrar contraseña hover','#3477bf','#edf6ff','#0055b3','#edf6ff',4.5,'Texto de marca oscuro'),
 ('Login, botón ingresar','#ffffff','#0067d8','#ffffff','#0067d8',4.5,'Sin cambio'),
 ('Viabilidad y auditoría, texto verde','#0d6b38','#dcf3e6','#0d6b38','#dcf3e6',4.5,'Centralizado en tokens; pasa'),
 ('Viabilidad y auditoría, texto amarillo','#92650a','#fdf0d2','#92650a','#fdf0d2',4.5,'Centralizado en tokens; 4.5428 sin redondear, pasa'),
 ('Viabilidad y auditoría, texto rojo','#a12020','#fbe0e0','#a12020','#fbe0e0',4.5,'Centralizado en tokens; pasa'),
 ('Semáforo, punto verde','#12a150','#ffffff','#12a150','#ffffff',3,'Sin cambio'),
 ('Semáforo, punto amarillo','#e2a500','#ffffff','#92650a','#ffffff',3,'Oscurecido'),
 ('Viabilidad/auditoría, borde amarillo','#d98f00','#ffffff','#92650a','#ffffff',3,'Oscurecido'),
 ('Semáforo, punto/borde rojo','#d64545','#ffffff','#d64545','#ffffff',3,'Sin cambio'),
 ('Semáforo sin datos, punto','#a3b1c2','#ffffff','#78869f','#ffffff',3,'Neutro oscurecido'),
 ('Check de oferta, icono','#a7b4c4','#ffffff','#78869f','#ffffff',3,'Neutro oscurecido y borde visible'),
 ('Oferta, icono fuente','#8b9ab1','#fafcfe','#52677b','#fafcfe',3,'Neutro oscurecido'),
 ('Invitación: Privada / Adjudicada','#ffffff','#4b1d87','#ffffff','#4b1d87',4.5,'Sin cambio; estado semántico'),
 ('Invitación: Borrador','#ffffff','#64748b','#ffffff','#64748b',4.5,'Sin cambio'),
 ('Invitación: Publicada','#ffffff','#1d7a46','#ffffff','#1d7a46',4.5,'Sin cambio'),
 ('Invitación: Cerrada','#ffffff','#92400e','#ffffff','#92400e',4.5,'Sin cambio'),
 ('Invitación: Anulada','#ffffff','#b42318','#ffffff','#b42318',4.5,'Sin cambio'),
 ('Banner, título y párrafo (extremo claro)','#ffffff','#0067d8','#ffffff','#0067d8',4.5,'Foto desplazada fuera del área de texto; ratio garantizado por CSS'),
 ('Banner, botón principal','#0055b3','#ffffff','#0055b3','#ffffff',4.5,'Sin cambio'),
 ('Banner, botón secundario hover','#ffffff',composite('#ffffff','#0067d8',.12),'#ffffff','#0055b3',4.5,'Fondo oscuro en hover'),
 ('Banner, anillo de foco','#0067d8','#0067d8','#ffffff','#0067d8',3,'Foco blanco específico; evitada sobrescritura azul de .modulos'),
]

if __name__ == '__main__':
    lines=['| Componente / uso | Par antes | Ratio antes · pasa | Par final | Ratio final · pasa | Umbral | Acción |', '|---|---|---|---|---|---|---|']
    evidence=[]
    for name, a, b, c, d, threshold, action in rows:
        old,new=ratio(a,b),ratio(c,d)
        assert new >= threshold, (name,new,threshold)
        lines.append(f'| {name} | `{fmt(a)}` / `{fmt(b)}` | {old:.2f}:1 · {"Sí" if old >= threshold else "**No**"} | `{fmt(c)}` / `{fmt(d)}` | **{new:.2f}:1 · Sí** | {threshold}:1 | {action} |')
        evidence.append(dict(component=name,before=[a,b],after=[c,d],before_ratio=old,after_ratio=new,threshold=threshold))
    p=Path(__file__).with_name('paleta-marca.md')
    start='<!-- TABLA_CONTRASTE -->'; end='<!-- FIN_TABLA_CONTRASTE -->'
    s=p.read_text(); head,tail=s.split(start,1)
    if end in tail: tail=tail.split(end,1)[1]
    p.write_text(head+start+'\n\n'+'\n'.join(lines)+'\n\n'+end+tail)
    Path(__file__).with_name('contraste').joinpath('pares-verificados.json').write_text(json.dumps(evidence,indent=2,ensure_ascii=False)+'\n')
    print(f'{len(rows)} pares finales pasan su umbral; tabla regenerada.')
