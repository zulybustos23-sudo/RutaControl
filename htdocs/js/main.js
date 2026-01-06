/**
 * main.js - JavaScript principal para Ruta Control
 * Funciones compartidas entre todos los dashboards
 */

// Configuración API
const API_URL = 'api/';

// ============= FUNCIONES DE UTILIDAD =============

function $(selector) {
    return document.querySelector(selector);
}

function $$(selector) {
    return document.querySelectorAll(selector);
}

function showLoading() {
    const loader = document.createElement('div');
    loader.id = 'loading';
    loader.innerHTML = `
        <div style="position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.7); display: flex; align-items: center; justify-content: center; z-index: 9999;">
            <div style="background: white; padding: 30px; border-radius: 15px; text-align: center;">
                <div style="font-size: 48px; margin-bottom: 15px;">⏳</div>
                <div style="font-size: 18px; color: #333;">Cargando...</div>
            </div>
        </div>
    `;
    document.body.appendChild(loader);
}

function hideLoading() {
    const loader = $('#loading');
    if (loader) loader.remove();
}

function showNotification(mensaje, tipo = 'info') {
    const colores = {
        success: '#43e97b',
        error: '#e74c3c',
        warning: '#fee140',
        info: '#667eea'
    };
    
    const notif = document.createElement('div');
    notif.style.cssText = `
        position: fixed;
        top: 20px;
        right: 20px;
        background: ${colores[tipo]};
        color: ${tipo === 'warning' ? '#333' : 'white'};
        padding: 20px 30px;
        border-radius: 10px;
        box-shadow: 0 10px 30px rgba(0,0,0,0.3);
        z-index: 10000;
        font-weight: bold;
        animation: slideIn 0.3s ease;
    `;
    notif.textContent = mensaje;
    document.body.appendChild(notif);
    
    setTimeout(() => {
        notif.style.animation = 'slideOut 0.3s ease';
        setTimeout(() => notif.remove(), 300);
    }, 3000);
}

// ============= FUNCIONES DE API =============

async function apiCall(endpoint, method = 'GET', data = null) {
    try {
        const options = {
            method: method,
            headers: {
                'Content-Type': 'application/json'
            }
        };
        
        if (data && method !== 'GET') {
            if (data instanceof FormData) {
                delete options.headers['Content-Type'];
                options.body = data;
            } else {
                options.body = JSON.stringify(data);
            }
        }
        
        const url = method === 'GET' && data 
            ? `${API_URL}${endpoint}?${new URLSearchParams(data)}`
            : `${API_URL}${endpoint}`;
        
        const response = await fetch(url, options);
        const result = await response.json();
        
        if (!result.exito) {
            throw new Error(result.mensaje || 'Error en la petición');
        }
        
        return result.datos;
    } catch (error) {
        console.error('Error API:', error);
        showNotification(error.message, 'error');
        throw error;
    }
}

// ============= GESTIÓN DE VEHÍCULOS =============

async function cargarVehiculos() {
    try {
        showLoading();
        const vehiculos = await apiCall('vehiculos.php', 'GET', { accion: 'listar' });
        mostrarVehiculos(vehiculos);
        return vehiculos;
    } catch (error) {
        console.error('Error cargando vehículos:', error);
    } finally {
        hideLoading();
    }
}

function mostrarVehiculos(vehiculos) {
    const tbody = $('#tablaVehiculos tbody');
    if (!tbody) return;
    
    if (vehiculos.length === 0) {
        tbody.innerHTML = '<tr><td colspan="7" style="text-align: center; padding: 30px;">No hay vehículos registrados</td></tr>';
        return;
    }
    
    tbody.innerHTML = vehiculos.map(v => `
        <tr>
            <td><strong>${v.placa}</strong></td>
            <td>${v.conductor || 'Sin asignar'}</td>
            <td>${v.ubicacion || 'Desconocida'}</td>
            <td>${v.velocidad || 0} km/h</td>
            <td>${v.combustible || 0}%</td>
            <td><span class="status-badge status-${v.estado}">${v.estado}</span></td>
            <td>
                <button class="btn btn-sm btn-primary" onclick="verDetalleVehiculo(${v.id})">
                    <i class="fas fa-eye"></i>
                </button>
                <button class="btn btn-sm btn-danger" onclick="bloquearVehiculo(${v.id})">
                    <i class="fas fa-lock"></i>
                </button>
            </td>
        </tr>
    `).join('');
}

async function verDetalleVehiculo(id) {
    try {
        const vehiculo = await apiCall('vehiculos.php', 'GET', { accion: 'obtener', id: id });
        
        // Crear modal con detalles
        const modal = document.createElement('div');
        modal.innerHTML = `
            <div style="position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.8); display: flex; align-items: center; justify-content: center; z-index: 9999;" onclick="this.remove()">
                <div style="background: white; padding: 30px; border-radius: 15px; max-width: 600px; width: 90%; color: #333;" onclick="event.stopPropagation()">
                    <h2 style="margin-bottom: 20px; color: #667eea;">
                        <i class="fas fa-car"></i> ${vehiculo.placa}
                    </h2>
                    <div style="line-height: 2;">
                        <strong>Marca/Modelo:</strong> ${vehiculo.marca} ${vehiculo.modelo} (${vehiculo.año})<br>
                        <strong>Propietario:</strong> ${vehiculo.propietario_nombre}<br>
                        <strong>Conductor:</strong> ${vehiculo.conductor_nombre || 'Sin asignar'}<br>
                        <strong>Estado:</strong> <span class="status-badge status-${vehiculo.estado}">${vehiculo.estado}</span><br>
                        <strong>Kilometraje:</strong> ${vehiculo.kilometraje_actual} km<br>
                        <strong>Dispositivo GPS:</strong> ${vehiculo.dispositivo_id || 'N/A'}<br>
                        <strong>Capacidad combustible:</strong> ${vehiculo.capacidad_combustible} litros
                    </div>
                    <button onclick="this.closest('div').parentElement.remove()" style="margin-top: 20px; padding: 10px 20px; background: #667eea; color: white; border: none; border-radius: 8px; cursor: pointer; font-weight: bold;">
                        Cerrar
                    </button>
                </div>
            </div>
        `;
        document.body.appendChild(modal);
    } catch (error) {
        console.error('Error:', error);
    }
}

async function bloquearVehiculo(id) {
    if (!confirm('¿Está seguro que desea bloquear el motor de este vehículo?')) {
        return;
    }
    
    try {
        showLoading();
        const formData = new FormData();
        formData.append('accion', 'bloquear');
        formData.append('vehiculo_id', id);
        formData.append('accion_bloqueo', 'bloquear');
        
        await apiCall('vehiculos.php', 'POST', formData);
        showNotification('Comando de bloqueo enviado exitosamente', 'success');
    } catch (error) {
        showNotification('Error al enviar comando de bloqueo', 'error');
    } finally {
        hideLoading();
    }
}

// ============= GESTIÓN DE ALERTAS =============

async function cargarAlertas(estado = 'todas', limite = 50) {
    try {
        const alertas = await apiCall('alerts.php', 'GET', { accion: 'listar', estado, limite });
        mostrarAlertas(alertas);
        return alertas;
    } catch (error) {
        console.error('Error cargando alertas:', error);
    }
}

function mostrarAlertas(alertas) {
    const lista = $('#alertasLista');
    if (!lista) return;
    
    if (alertas.length === 0) {
        lista.innerHTML = '<div style="text-align: center; padding: 20px; color: #888;">No hay alertas</div>';
        return;
    }
    
    lista.innerHTML = alertas.slice(0, 5).map(a => {
        const iconos = {
            velocidad: 'fa-tachometer-alt',
            combustible: 'fa-gas-pump',
            panico: 'fa-exclamation-triangle',
            geovalla: 'fa-map-marker-alt',
            mantenimiento: 'fa-wrench',
            bateria: 'fa-battery-quarter'
        };
        
        return `
            <div class="alert-item">
                <div class="alert-icon">
                    <i class="fas ${iconos[a.tipo] || 'fa-bell'}"></i>
                </div>
                <div class="alert-content">
                    <div class="alert-title">${a.descripcion}</div>
                    <div class="alert-time">
                        ${a.placa} - ${formatearFecha(a.fecha_alerta)}
                    </div>
                </div>
            </div>
        `;
    }).join('');
}

async function atenderAlerta(id) {
    try {
        const formData = new FormData();
        formData.append('accion', 'atender');
        formData.append('id', id);
        formData.append('estado', 'atendida');
        
        await apiCall('alerts.php', 'POST', formData);
        showNotification('Alerta marcada como atendida', 'success');
        cargarAlertas();
    } catch (error) {
        showNotification('Error al atender alerta', 'error');
    }
}

// ============= REPORTES =============

async function cargarResumen() {
    try {
        const resumen = await apiCall('reportes.php', 'GET', { accion: 'resumen' });
        
        // Actualizar tarjetas de estadísticas
        if ($('#totalVehiculos')) $('#totalVehiculos').textContent = resumen.total_vehiculos;
        if ($('#vehiculosActivos')) $('#vehiculosActivos').textContent = resumen.vehiculos_activos;
        if ($('#alertasActivas')) $('#alertasActivas').textContent = resumen.alertas_pendientes;
        if ($('#consumoCombustible')) $('#consumoCombustible').textContent = Math.round(resumen.consumo_combustible.litros);
        
        return resumen;
    } catch (error) {
        console.error('Error cargando resumen:', error);
    }
}

// ============= FUNCIONES DE FORMATO =============

function formatearFecha(fecha) {
    const date = new Date(fecha);
    const ahora = new Date();
    const diff = Math.floor((ahora - date) / 1000); // segundos
    
    if (diff < 60) return 'Hace ' + diff + ' segundos';
    if (diff < 3600) return 'Hace ' + Math.floor(diff / 60) + ' minutos';
    if (diff < 86400) return 'Hace ' + Math.floor(diff / 3600) + ' horas';
    
    return date.toLocaleDateString('es-ES', {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit'
    });
}

function formatearNumero(numero, decimales = 0) {
    return new Intl.NumberFormat('es-ES', {
        minimumFractionDigits: decimales,
        maximumFractionDigits: decimales
    }).format(numero);
}

// ============= MAPAS =============

let mapaGlobal = null;
let markersGlobal = {};

function inicializarMapa(elementId = 'map', center = [-0.1807, -78.4678], zoom = 13) {
    mapaGlobal = L.map(elementId).setView(center, zoom);
    
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        attribution: '© OpenStreetMap contributors',
        maxZoom: 19
    }).addTo(mapaGlobal);
    
    return mapaGlobal;
}

function agregarMarkerVehiculo(vehiculo) {
    if (!mapaGlobal) return;
    
    const color = vehiculo.motor_encendido ? '#43e97b' : '#e74c3c';
    const icon = L.divIcon({
        className: 'custom-marker',
        html: `<div style="background: ${color}; width: 30px; height: 30px; border-radius: 50%; border: 3px solid white; box-shadow: 0 2px 10px rgba(0,0,0,0.3); display: flex; align-items: center; justify-content: center; color: white; font-weight: bold; font-size: 12px;">
            <i class="fas fa-car"></i>
        </div>`,
        iconSize: [30, 30]
    });
    
    const marker = L.marker([vehiculo.ultima_lat, vehiculo.ultima_lng], { icon }).addTo(mapaGlobal);
    marker.bindPopup(`
        <strong>${vehiculo.placa}</strong><br>
        Velocidad: ${vehiculo.velocidad_actual || 0} km/h<br>
        Combustible: ${vehiculo.combustible_actual || 0}%<br>
        Estado: ${vehiculo.motor_encendido ? 'En movimiento' : 'Detenido'}
    `);
    
    markersGlobal[vehiculo.id] = marker;
    return marker;
}

function actualizarMarkerVehiculo(vehiculo) {
    if (markersGlobal[vehiculo.id]) {
        markersGlobal[vehiculo.id].setLatLng([vehiculo.ultima_lat, vehiculo.ultima_lng]);
        markersGlobal[vehiculo.id].setPopupContent(`
            <strong>${vehiculo.placa}</strong><br>
            Velocidad: ${vehiculo.velocidad_actual || 0} km/h<br>
            Combustible: ${vehiculo.combustible_actual || 0}%
        `);
    } else {
        agregarMarkerVehiculo(vehiculo);
    }
}

// ============= AUTO-ACTUALIZACIÓN =============

function iniciarAutoActualizacion(intervalo = 30000) {
    setInterval(async () => {
        try {
            await cargarResumen();
            await cargarAlertas('pendiente', 10);
            
            const vehiculos = await cargarVehiculos();
            if (mapaGlobal && vehiculos) {
                vehiculos.forEach(v => {
                    if (v.ultima_lat && v.ultima_lng) {
                        actualizarMarkerVehiculo(v);
                    }
                });
            }
        } catch (error) {
            console.error('Error en auto-actualización:', error);
        }
    }, intervalo);
}

// ============= ESTILOS CSS DINÁMICOS =============

const estiloCSS = document.createElement('style');
estiloCSS.textContent = `
    @keyframes slideIn {
        from { transform: translateX(100%); opacity: 0; }
        to { transform: translateX(0); opacity: 1; }
    }
    @keyframes slideOut {
        from { transform: translateX(0); opacity: 1; }
        to { transform: translateX(100%); opacity: 0; }
    }
`;
document.head.appendChild(estiloCSS);

console.log('✅ main.js cargado correctamente');