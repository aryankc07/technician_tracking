(() => {
    'use strict';

    const container = document.getElementById('admin-technician-map');
    const canvas = document.getElementById('admin-technician-map-canvas');
    const status = document.getElementById('admin-map-status');
    const tileStatus = document.getElementById('admin-map-tile-status');
    if (!container || !canvas || !status || !tileStatus) {
        return;
    }

    if (!window.L) {
        status.textContent = 'The map library could not be loaded. Technician locations are unavailable on the map.';
        status.classList.add('text-danger');
        return;
    }

    const map = window.L.map(canvas).setView([27.7172, 85.3240], 13);
    const streetLayer = window.L.tileLayer(
        'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',
        {
            maxZoom: 19,
            attribution: '&copy; OpenStreetMap contributors',
        }
    ).addTo(map);
    const satelliteImageryLayer = window.L.tileLayer(
        'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
        {
            maxNativeZoom: 18,
            maxZoom: 19,
            attribution: '&copy; Esri, Maxar, Earthstar Geographics, and the GIS User Community',
        }
    );
    const placeNamesLayer = window.L.tileLayer(
        'https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}',
        {
            maxZoom: 19,
            attribution: '&copy; Esri, HERE, Garmin, OpenStreetMap contributors, and the GIS user community',
        }
    );
    const satelliteLayer = window.L.layerGroup([satelliteImageryLayer, placeNamesLayer]);
    window.L.control.layers(
        {
            'Street map': streetLayer,
            'Satellite imagery': satelliteLayer,
        },
        null,
        { collapsed: false }
    ).addTo(map);

    function setTileStatus(message, isError) {
        tileStatus.textContent = message;
        tileStatus.classList.toggle('text-danger', isError);
        tileStatus.classList.toggle('text-muted', !isError);
    }

    [streetLayer, satelliteImageryLayer, placeNamesLayer].forEach((layer) => {
        layer.on('tileerror', () => {
            if (map.hasLayer(layer)) {
                setTileStatus(
                    'Map tiles could not be loaded. Try the other map layer or check your internet connection.',
                    true
                );
            }
        });
    });
    map.on('baselayerchange', (event) => {
        setTileStatus(`${event.name} selected. Map imagery requires an internet connection.`, false);
    });

    const markers = new Map();
    const apiUrl = container.dataset.apiUrl;
    let requestInProgress = false;
    let hasFitLocations = false;
    let refreshTimer;

    function markerColor(technician) {
        if (technician.stale) {
            return '#6c757d';
        }
        if (technician.is_busy) {
            return '#dc3545';
        }
        return technician.is_available ? '#198754' : '#0d6efd';
    }

    function createPopup(technician) {
        const popup = document.createElement('div');
        const name = document.createElement('strong');
        name.textContent = technician.name;
        const state = document.createElement('p');
        state.className = 'mb-1';
        state.textContent = technician.stale
            ? 'Offline / stale'
            : technician.is_busy
                ? 'Busy with an active job'
                : technician.is_available
                    ? 'Available'
                    : 'Unavailable';
        const age = document.createElement('p');
        age.className = 'mb-1';
        age.textContent = `Last update: ${Math.floor(technician.age_seconds)} seconds ago`;
        const accuracy = document.createElement('p');
        accuracy.className = 'mb-0';
        accuracy.textContent = technician.accuracy === null
            ? 'Accuracy: not reported'
            : `Device-reported accuracy: ${technician.accuracy.toFixed(0)} m`;
        popup.append(name, state, age, accuracy);
        return popup;
    }

    function showError(message) {
        status.textContent = message;
        status.classList.add('text-danger');
    }

    async function refreshLocations() {
        if (requestInProgress) {
            return;
        }
        requestInProgress = true;
        try {
            const response = await fetch(apiUrl, {
                method: 'GET',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });
            let result;
            try {
                result = await response.json();
            } catch {
                throw new Error('The technician location service returned an invalid response.');
            }
            if (!response.ok) {
                throw new Error(typeof result.error === 'string'
                    ? result.error
                    : 'Technician locations could not be loaded.');
            }
            if (!Array.isArray(result.technicians)) {
                throw new Error('The technician location service returned unexpected data.');
            }

            const visibleIds = new Set();
            const validLocations = [];
            result.technicians.forEach((technician) => {
                const latitude = Number(technician.latitude);
                const longitude = Number(technician.longitude);
                if (!Number.isFinite(latitude) || latitude < -90 || latitude > 90
                    || !Number.isFinite(longitude) || longitude < -180 || longitude > 180) {
                    return;
                }

                const id = String(technician.id);
                visibleIds.add(id);
                validLocations.push([latitude, longitude]);
                const color = markerColor(technician);
                const marker = markers.get(id);
                if (marker) {
                    marker.setLatLng([latitude, longitude]);
                    marker.setStyle({ color, fillColor: color });
                    const popup = marker.getPopup();
                    if (popup) {
                        popup.setContent(createPopup(technician));
                    }
                } else {
                    const newMarker = window.L.circleMarker([latitude, longitude], {
                        radius: 9,
                        color,
                        fillColor: color,
                        fillOpacity: 0.9,
                        weight: 3,
                    }).addTo(map);
                    newMarker.bindPopup(createPopup(technician));
                    markers.set(id, newMarker);
                }
            });

            markers.forEach((marker, id) => {
                if (!visibleIds.has(id)) {
                    map.removeLayer(marker);
                    markers.delete(id);
                }
            });

            status.classList.remove('text-danger');
            if (validLocations.length === 0) {
                status.textContent = 'No approved technicians have shared a location yet.';
            } else {
                const staleCount = result.technicians.filter((technician) => technician.stale).length;
                status.textContent = `Showing ${validLocations.length} technician location${validLocations.length === 1 ? '' : 's'}; `
                    + `${staleCount} marked offline or stale. Updated ${new Date().toLocaleTimeString()}.`;
                if (!hasFitLocations) {
                    map.fitBounds(validLocations, { padding: [30, 30], maxZoom: 14 });
                    hasFitLocations = true;
                }
            }
        } catch (error) {
            showError(error.message || 'Technician locations could not be loaded.');
        } finally {
            requestInProgress = false;
        }
    }

    window.setTimeout(() => map.invalidateSize(), 0);
    refreshLocations();
    refreshTimer = window.setInterval(refreshLocations, 10000);
    window.addEventListener('pagehide', () => window.clearInterval(refreshTimer), { once: true });
})();
