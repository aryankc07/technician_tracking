(function () {
    'use strict';

    const STATUS_LABELS = {
        pending: 'Pending',
        accepted: 'Accepted',
        rejected: 'Rejected',
        on_the_way: 'On the way',
        in_progress: 'In progress',
        completed: 'Completed',
        cancelled: 'Cancelled'
    };

    function readCoordinates(latitude, longitude) {
        const lat = Number(latitude);
        const lng = Number(longitude);
        if (latitude === '' || longitude === '' || !Number.isFinite(lat) || !Number.isFinite(lng)) {
            return null;
        }
        if (lat < -90 || lat > 90 || lng < -180 || lng > 180) {
            return null;
        }
        return { latitude: lat, longitude: lng };
    }

    function distanceInKilometres(pointA, pointB) {
        const radians = function (degrees) {
            return degrees * Math.PI / 180;
        };
        const latitudeDelta = radians(pointB.latitude - pointA.latitude);
        const longitudeDelta = radians(pointB.longitude - pointA.longitude);
        const latitudeA = radians(pointA.latitude);
        const latitudeB = radians(pointB.latitude);
        const haversine = Math.sin(latitudeDelta / 2) ** 2
            + Math.cos(latitudeA) * Math.cos(latitudeB) * Math.sin(longitudeDelta / 2) ** 2;
        const boundedHaversine = Math.min(1, Math.max(0, haversine));

        // This is the Haversine formula: it estimates great-circle distance between coordinates.
        return 6371 * 2 * Math.atan2(
            Math.sqrt(boundedHaversine),
            Math.sqrt(1 - boundedHaversine)
        );
    }

    function formatRouteDistance(metres) {
        return metres < 1000
            ? Math.round(metres / 10) * 10 + ' m'
            : (metres / 1000).toFixed(1) + ' km';
    }

    function formatRouteDuration(seconds) {
        const minutes = Math.max(1, Math.ceil(seconds / 60));
        if (minutes < 60) {
            return minutes + ' min (approx.)';
        }
        const hours = Math.floor(minutes / 60);
        const remainingMinutes = minutes % 60;
        return hours + ' hr' + (remainingMinutes > 0 ? ' ' + remainingMinutes + ' min' : '')
            + ' (approx.)';
    }

    function describeRouteStep(step) {
        const maneuver = step.maneuver || {};
        const type = String(maneuver.type || '').toLowerCase();
        const modifier = String(maneuver.modifier || '').toLowerCase();
        const roadName = typeof step.name === 'string' ? step.name.trim() : '';
        const onRoad = roadName ? ' on ' + roadName : '';
        const ontoRoad = roadName ? ' onto ' + roadName : '';
        let instruction;

        switch (type) {
            case 'depart':
                instruction = 'Start' + (modifier ? ' heading ' + modifier : '') + onRoad;
                break;
            case 'arrive':
                instruction = 'Arrive at the customer location';
                break;
            case 'turn':
                instruction = 'Turn ' + (modifier || 'at the next junction') + ontoRoad;
                break;
            case 'continue':
            case 'new name':
                instruction = 'Continue ' + (modifier || 'straight') + onRoad;
                break;
            case 'merge':
                instruction = 'Merge ' + (modifier || 'onto the road') + ontoRoad;
                break;
            case 'fork':
                instruction = 'At the fork, keep ' + (modifier || 'straight') + onRoad;
                break;
            case 'end of road':
                instruction = 'At the end of the road, turn ' + (modifier || 'ahead') + ontoRoad;
                break;
            case 'on ramp':
                instruction = 'Take the ramp' + (roadName ? ' toward ' + roadName : '');
                break;
            case 'off ramp':
                instruction = 'Take the exit' + (roadName ? ' toward ' + roadName : '');
                break;
            case 'roundabout':
            case 'rotary':
                instruction = 'Enter the roundabout' + (roadName ? ' toward ' + roadName : '');
                break;
            case 'roundabout turn':
                instruction = 'At the roundabout, take the indicated exit' + ontoRoad;
                break;
            case 'exit roundabout':
                instruction = 'Leave the roundabout' + ontoRoad;
                break;
            default:
                instruction = 'Continue' + onRoad;
        }

        return instruction + (Number.isFinite(Number(step.distance))
            && Number(step.distance) >= 5
            ? ' (' + formatRouteDistance(Number(step.distance)) + ')'
            : '');
    }

    function createRoadGuidance(map, customerPoint, statusElement, distanceElement, durationElement, directionsElement) {
        let lastSuccessfulOrigin = null;
        let lastRequestAt = 0;
        let retryAfter = 0;
        let requestInFlight = false;
        let routeRequestId = 0;
        let routeController = null;

        function clear(message) {
            routeRequestId += 1;
            if (routeController) {
                routeController.abort();
                routeController = null;
            }
            requestInFlight = false;
            if (map) {
                map.clearRoute();
            }
            if (distanceElement) {
                distanceElement.textContent = 'Unavailable';
            }
            if (durationElement) {
                durationElement.textContent = 'Unavailable';
            }
            if (directionsElement) {
                directionsElement.textContent = '';
            }
            if (statusElement) {
                statusElement.textContent = message;
            }
            lastSuccessfulOrigin = null;
        }

        function renderDirections(steps) {
            if (!directionsElement) {
                return;
            }
            directionsElement.textContent = '';
            steps.forEach(function (step) {
                const item = document.createElement('li');
                item.textContent = describeRouteStep(step);
                directionsElement.appendChild(item);
            });
        }

        async function update(origin) {
            if (!customerPoint) {
                clear('Customer coordinates are missing; road directions are unavailable.');
                return;
            }
            if (!origin) {
                clear('Waiting for the technician location to calculate a road route.');
                return;
            }

            const now = Date.now();
            if (requestInFlight || now < retryAfter) {
                return;
            }
            if (lastSuccessfulOrigin) {
                const movementKm = distanceInKilometres(lastSuccessfulOrigin, origin);
                if (movementKm < 0.1 || now - lastRequestAt < 20000) {
                    return;
                }
            }

            requestInFlight = true;
            lastRequestAt = now;
            if (statusElement) {
                statusElement.textContent = lastSuccessfulOrigin
                    ? 'Refreshing the road route...'
                    : 'Calculating the road route...';
            }

            const coordinates = origin.longitude.toFixed(6) + ',' + origin.latitude.toFixed(6)
                + ';' + customerPoint.longitude.toFixed(6) + ',' + customerPoint.latitude.toFixed(6);
            const routeUrl = 'https://router.project-osrm.org/route/v1/driving/' + coordinates
                + '?overview=full&steps=true&geometries=geojson&alternatives=false';
            const controller = new AbortController();
            const requestId = ++routeRequestId;
            routeController = controller;
            const timeoutId = window.setTimeout(function () {
                controller.abort();
            }, 12000);

            try {
                const response = await fetch(routeUrl, {
                    signal: controller.signal,
                    cache: 'no-store'
                });
                if (requestId !== routeRequestId) {
                    return;
                }
                if (!response.ok) {
                    throw new Error('The route service returned an error.');
                }
                const result = await response.json();
                if (requestId !== routeRequestId) {
                    return;
                }
                const route = Array.isArray(result.routes) ? result.routes[0] : null;
                if (result.code !== 'Ok' || !route || !route.geometry
                    || !Array.isArray(route.geometry.coordinates)
                    || !Array.isArray(route.legs) || !route.legs[0]
                    || !Array.isArray(route.legs[0].steps)
                    || !Number.isFinite(Number(route.distance))
                    || !Number.isFinite(Number(route.duration))) {
                    throw new Error('A road route was not found.');
                }

                const routePoints = route.geometry.coordinates.map(function (coordinate) {
                    return {
                        latitude: Number(coordinate[1]),
                        longitude: Number(coordinate[0])
                    };
                }).filter(function (point) {
                    return Number.isFinite(point.latitude)
                        && Number.isFinite(point.longitude)
                        && point.latitude >= -90 && point.latitude <= 90
                        && point.longitude >= -180 && point.longitude <= 180;
                });
                if (routePoints.length < 2) {
                    throw new Error('The route response did not contain enough map points.');
                }

                if (map) {
                    map.setRoute(routePoints);
                }
                lastSuccessfulOrigin = origin;
                retryAfter = 0;
                if (distanceElement) {
                    distanceElement.textContent = formatRouteDistance(Number(route.distance));
                }
                if (durationElement) {
                    durationElement.textContent = formatRouteDuration(Number(route.duration));
                }
                renderDirections(route.legs[0].steps);
                if (statusElement) {
                    statusElement.textContent = 'Driving directions from the technician to the customer. Route uses OpenStreetMap data and has no live traffic.';
                }
            } catch (error) {
                if (requestId !== routeRequestId) {
                    return;
                }
                retryAfter = Date.now() + 30000;
                lastSuccessfulOrigin = null;
                if (map) {
                    map.clearRoute();
                }
                if (distanceElement) {
                    distanceElement.textContent = 'Road route unavailable';
                }
                if (durationElement) {
                    durationElement.textContent = 'Unavailable';
                }
                if (directionsElement) {
                    directionsElement.textContent = '';
                }
                if (statusElement) {
                    statusElement.textContent = 'Road directions could not be loaded. Live location tracking continues.';
                }
            } finally {
                window.clearTimeout(timeoutId);
                if (requestId === routeRequestId) {
                    routeController = null;
                    requestInFlight = false;
                }
            }
        }

        return {
            update: update,
            clear: clear
        };
    }

    function createMap(mapElement, customerPoint, initialTechnicianPoint, messageElement) {
        if (!mapElement || typeof window.L === 'undefined') {
            if (messageElement) {
                messageElement.textContent = 'The map library is unavailable. Location and booking details can still update.';
            }
            return null;
        }

        try {
            const startingPoint = customerPoint || initialTechnicianPoint || {
                latitude: 27.7172,
                longitude: 85.3240
            };
            const map = window.L.map(mapElement).setView(
                [startingPoint.latitude, startingPoint.longitude],
                13
            );
            const streetLayer = window.L.tileLayer(
                'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',
                {
                    maxZoom: 19,
                    attribution: '&copy; OpenStreetMap contributors'
                }
            ).addTo(map);
            const satelliteImageryLayer = window.L.tileLayer(
                'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
                {
                    maxNativeZoom: 18,
                    maxZoom: 19,
                    attribution: '&copy; Esri, Maxar, Earthstar Geographics, and the GIS User Community'
                }
            );
            const placeNamesLayer = window.L.tileLayer(
                'https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}',
                {
                    maxZoom: 19,
                    attribution: '&copy; Esri, HERE, Garmin, OpenStreetMap contributors, and the GIS user community'
                }
            );
            const satelliteLayer = window.L.layerGroup([satelliteImageryLayer, placeNamesLayer]);
            window.L.control.layers(
                {
                    'Street map': streetLayer,
                    'Satellite imagery': satelliteLayer
                },
                null,
                { collapsed: false }
            ).addTo(map);
            [streetLayer, satelliteImageryLayer, placeNamesLayer].forEach(function (layer) {
                layer.on('tileerror', function () {
                    if (map.hasLayer(layer) && messageElement) {
                        messageElement.textContent = 'Map tiles could not be loaded. Try the other map layer or check your internet connection.';
                    }
                });
            });
            map.on('baselayerchange', function (event) {
                if (messageElement) {
                    messageElement.textContent = event.name + ' selected. Map imagery requires an internet connection.';
                }
            });

            let technicianMarker = null;
            let animationFrame = null;
            let hasFittedPoints = false;
            const trailLine = window.L.polyline([], {
                color: '#e68a00',
                weight: 4,
                opacity: 0.9,
                dashArray: '7 7'
            }).addTo(map);
            const routeOutline = window.L.polyline([], {
                color: '#ffffff',
                weight: 10,
                opacity: 0.9
            }).addTo(map);
            const routeLine = window.L.polyline([], {
                color: '#1463d5',
                weight: 6,
                opacity: 0.95
            }).addTo(map);
            if (customerPoint) {
                window.L.circleMarker(
                    [customerPoint.latitude, customerPoint.longitude],
                    {
                        radius: 8,
                        color: '#176b48',
                        fillColor: '#35a66f',
                        fillOpacity: 1,
                        weight: 3
                    }
                ).addTo(map).bindTooltip('Customer service location');
            }

            function fitVisiblePoints(points) {
                if (hasFittedPoints) {
                    return;
                }
                const validPoints = points.filter(Boolean);
                if (validPoints.length === 0) {
                    return;
                }
                const bounds = window.L.latLngBounds(
                    validPoints.map(function (point) {
                        return [point.latitude, point.longitude];
                    })
                );
                map.fitBounds(bounds, { padding: [28, 28], maxZoom: 15 });
                hasFittedPoints = true;
            }

            function setTechnicianPosition(point, animate) {
                if (!point) {
                    return;
                }
                const target = window.L.latLng(point.latitude, point.longitude);
                if (!technicianMarker) {
                    technicianMarker = window.L.circleMarker(target, {
                        radius: 9,
                        color: '#0c3f70',
                        fillColor: '#2d8bd0',
                        fillOpacity: 1
                    }).addTo(map).bindTooltip('Technician');
                    fitVisiblePoints([point, customerPoint]);
                } else if (animate) {
                    if (animationFrame !== null) {
                        window.cancelAnimationFrame(animationFrame);
                    }
                    const from = technicianMarker.getLatLng();
                    const startedAt = performance.now();
                    const duration = 800;
                    const animateStep = function (now) {
                        const progress = Math.min(1, (now - startedAt) / duration);
                        const eased = 1 - Math.pow(1 - progress, 3);
                        technicianMarker.setLatLng([
                            from.lat + (target.lat - from.lat) * eased,
                            from.lng + (target.lng - from.lng) * eased
                        ]);
                        if (progress < 1) {
                            animationFrame = window.requestAnimationFrame(animateStep);
                        } else {
                            animationFrame = null;
                        }
                    };
                    animationFrame = window.requestAnimationFrame(animateStep);
                } else {
                    technicianMarker.setLatLng(target);
                }
            }

            function setTrail(points) {
                const validPoints = points.filter(function (point) {
                    return point && Number.isFinite(point.latitude) && Number.isFinite(point.longitude);
                });
                trailLine.setLatLngs(validPoints.map(function (point) {
                    return [point.latitude, point.longitude];
                }));
                if (validPoints.length > 0) {
                    fitVisiblePoints(validPoints.concat(customerPoint ? [customerPoint] : []));
                }
            }

            function setRoute(points) {
                if (!Array.isArray(points) || points.length < 2) {
                    clearRoute();
                    return;
                }
                const latLngs = points.map(function (point) {
                    return [point.latitude, point.longitude];
                });
                routeOutline.setLatLngs(latLngs);
                routeLine.setLatLngs(latLngs);
                routeOutline.bringToFront();
                routeLine.bringToFront();
            }

            function clearRoute() {
                routeOutline.setLatLngs([]);
                routeLine.setLatLngs([]);
            }

            if (initialTechnicianPoint) {
                setTechnicianPosition(initialTechnicianPoint, false);
            }

            return {
                setTechnicianPosition: setTechnicianPosition,
                setTrail: setTrail,
                setRoute: setRoute,
                clearRoute: clearRoute
            };
        } catch (error) {
            if (messageElement) {
                messageElement.textContent = 'The map could not be displayed. Location and booking details can still update.';
            }
            return null;
        }
    }

    function displayTechnicianTracking() {
        const root = document.getElementById('technician-tracking');
        if (!root) {
            return;
        }

        const message = document.getElementById('technician-tracking-message');
        const mapMessage = document.getElementById('technician-map-message');
        const accuracyText = document.getElementById('technician-location-accuracy');
        const sharingButton = document.getElementById('location-sharing-toggle');
        const simulationButton = document.getElementById('location-simulation-toggle');
        const customerPoint = readCoordinates(root.dataset.customerLat, root.dataset.customerLng);
        let lastPosition = readCoordinates(root.dataset.startLat, root.dataset.startLng);
        let map = createMap(
            document.getElementById('technician-tracking-map'),
            customerPoint,
            lastPosition,
            mapMessage
        );
        const routeGuidance = createRoadGuidance(
            map,
            customerPoint,
            document.getElementById('technician-route-status'),
            document.getElementById('technician-route-distance'),
            document.getElementById('technician-route-duration'),
            document.getElementById('technician-directions')
        );
        let watchId = null;
        let sendTimer = null;
        let simulationTimer = null;
        let sharing = false;
        let devicePositionAvailable = false;
        let simulating = false;
        let sending = false;
        let simulationStep = 0;
        let simulationStart = null;
        let lastAccuracy = null;
        let lastSpeed = null;

        function setMessage(text, isError) {
            message.textContent = text;
            message.classList.toggle('text-danger', Boolean(isError));
            message.classList.toggle('text-muted', !isError);
        }

        function updatePositionOnMap(point, animate) {
            if (map) {
                map.setTechnicianPosition(point, animate);
            }
            routeGuidance.update(point);
        }

        if (lastPosition) {
            routeGuidance.update(lastPosition);
        }

        async function sendLocation(point, accuracy, speed, simulationWrite) {
            if (sending) {
                return;
            }
            sending = true;
            try {
                const response = await fetch(root.dataset.updateUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': root.dataset.csrfToken
                    },
                    body: JSON.stringify({
                        booking_id: Number(root.dataset.bookingId),
                        latitude: point.latitude,
                        longitude: point.longitude,
                        accuracy: accuracy,
                        speed: speed
                    })
                });
                const result = await response.json();
                if (!response.ok) {
                    if (response.status !== 429 && response.status >= 400 && response.status < 500) {
                        stopSharing(false);
                        stopSimulation(false);
                    }
                    setMessage(result.error || 'The location update was rejected.', true);
                    return false;
                }
                if (simulationWrite && simulating) {
                    setMessage('Simulation is active. These coordinates are simulated, not GPS readings.', false);
                } else if (!simulationWrite && sharing) {
                    setMessage('Location shared. Updates are sent every five seconds while this page is open.', false);
                }
                return true;
            } catch (error) {
                setMessage('Could not send the location. Check your connection; sharing will retry.', true);
                return false;
            } finally {
                sending = false;
            }
        }

        function stopSharing(showMessage) {
            if (watchId !== null && navigator.geolocation) {
                navigator.geolocation.clearWatch(watchId);
                watchId = null;
            }
            if (sendTimer !== null) {
                window.clearInterval(sendTimer);
                sendTimer = null;
            }
            sharing = false;
            devicePositionAvailable = false;
            sharingButton.textContent = 'Start sharing location';
            sharingButton.setAttribute('aria-pressed', 'false');
            if (showMessage) {
                setMessage('Location sharing is stopped.', false);
            }
        }

        function stopSimulation(showMessage) {
            if (simulationTimer !== null) {
                window.clearInterval(simulationTimer);
                simulationTimer = null;
            }
            simulating = false;
            simulationButton.textContent = 'Start simulation mode';
            if (showMessage) {
                setMessage('Simulation stopped. These coordinates were simulated, not GPS readings.', false);
            }
        }

        function startSharing() {
            if (!navigator.geolocation) {
                setMessage('This browser does not provide geolocation. You can try simulation mode instead.', true);
                return;
            }

            stopSimulation(false);
            sharing = true;
            devicePositionAvailable = false;
            lastAccuracy = null;
            lastSpeed = null;
            sharingButton.textContent = 'Stop sharing location';
            sharingButton.setAttribute('aria-pressed', 'true');
            setMessage('Waiting for the browser to provide your location…', false);

            try {
                // Watch for fresh readings, then let the five-second timer control server writes.
                watchId = navigator.geolocation.watchPosition(
                    function (position) {
                        lastPosition = {
                            latitude: position.coords.latitude,
                            longitude: position.coords.longitude
                        };
                        lastAccuracy = position.coords.accuracy;
                        lastSpeed = position.coords.speed;
                        devicePositionAvailable = true;
                        root.dataset.startLat = String(lastPosition.latitude);
                        root.dataset.startLng = String(lastPosition.longitude);
                        simulationButton.disabled = !customerPoint;
                        updatePositionOnMap(lastPosition, true);
                        accuracyText.textContent = 'Device reported ' + lastAccuracy.toFixed(1) + ' m; accuracy is not guaranteed.';
                        setMessage('Device location acquired. Sharing continues while this page is open.', false);
                        if (sendTimer === null) {
                            sendLocation(lastPosition, lastAccuracy, lastSpeed, false);
                        }
                    },
                    function (error) {
                        stopSharing(false);
                        if (error.code === 1) {
                            setMessage('Location permission was denied. Allow location access in browser settings or use simulation mode.', true);
                        } else if (error.code === 2) {
                            setMessage('The device could not determine a location. Check device settings or use simulation mode.', true);
                        } else if (error.code === 3) {
                            setMessage('The device location request timed out. Start sharing again or use simulation mode.', true);
                        } else {
                            setMessage('An unexpected geolocation error occurred. Try again or use simulation mode.', true);
                        }
                    },
                    {
                        enableHighAccuracy: true,
                        maximumAge: 0,
                        timeout: 15000
                    }
                );
                sendTimer = window.setInterval(function () {
                    if (sharing && devicePositionAvailable && lastPosition) {
                        sendLocation(lastPosition, lastAccuracy, lastSpeed, false);
                    }
                }, 5000);
            } catch (error) {
                stopSharing(false);
                setMessage('The browser could not start geolocation. Try simulation mode instead.', true);
            }
        }

        function startSimulation() {
            if (!customerPoint) {
                setMessage('Customer map coordinates are not available, so simulation cannot start.', true);
                return;
            }

            stopSharing(false);
            simulationStart = lastPosition || readCoordinates(root.dataset.startLat, root.dataset.startLng);
            let usedSyntheticStart = false;
            if (!simulationStart) {
                simulationStart = {
                    latitude: Math.max(-89.99, Math.min(89.99, customerPoint.latitude + 0.008)),
                    longitude: Math.max(-179.99, Math.min(179.99, customerPoint.longitude - 0.006))
                };
                usedSyntheticStart = true;
            }

            const startDistance = distanceInKilometres(simulationStart, customerPoint);
            if (usedSyntheticStart) {
                setMessage('Simulation mode is using a generated start near the customer because no saved location is available. These coordinates are not GPS readings.', false);
            } else if (startDistance < 0.05) {
                // Seed data can place both markers together; use a visibly separate, explicitly simulated start for the demo.
                simulationStart = {
                    latitude: Math.max(-89.99, Math.min(89.99, customerPoint.latitude + 0.008)),
                    longitude: Math.max(-179.99, Math.min(179.99, customerPoint.longitude - 0.006))
                };
                setMessage('Simulation mode: using a short simulated approach because the stored position is already at the customer location.', false);
            } else {
                setMessage('Simulation mode is moving from the stored position toward the customer. These coordinates are not GPS readings.', false);
            }

            simulating = true;
            simulationStep = 0;
            simulationButton.textContent = 'Stop simulation';
            lastPosition = simulationStart;
            updatePositionOnMap(lastPosition, false);
            simulationTimer = window.setInterval(function () {
                // Interpolate twenty straight-line points, spaced beyond the API's two-second limit.
                simulationStep += 1;
                const progress = Math.min(1, simulationStep / 20);
                lastPosition = {
                    latitude: simulationStart.latitude
                        + (customerPoint.latitude - simulationStart.latitude) * progress,
                    longitude: simulationStart.longitude
                        + (customerPoint.longitude - simulationStart.longitude) * progress
                };
                root.dataset.startLat = String(lastPosition.latitude);
                root.dataset.startLng = String(lastPosition.longitude);
                updatePositionOnMap(lastPosition, true);
                accuracyText.textContent = 'Simulation coordinates; device accuracy is not available.';
                sendLocation(lastPosition, null, null, true);

                if (progress >= 1) {
                    stopSimulation(false);
                    setMessage('The simulated journey reached the customer. No GPS reading was made.', false);
                }
            }, 2500);
        }

        sharingButton.addEventListener('click', function () {
            if (sharing) {
                stopSharing(true);
            } else {
                startSharing();
            }
        });
        simulationButton.addEventListener('click', function () {
            if (simulating) {
                stopSimulation(true);
            } else {
                startSimulation();
            }
        });
        window.addEventListener('pagehide', function () {
            stopSharing(false);
            stopSimulation(false);
        });
    }

    function displayCustomerTracking() {
        const root = document.getElementById('customer-tracking');
        if (!root || root.dataset.enabled !== '1') {
            return;
        }

        const bookingId = Number(root.dataset.bookingId);
        const locationUrl = root.dataset.locationUrl;
        const mapMessage = document.getElementById('tracking-map-message');
        const dataMessage = document.getElementById('tracking-data-status');
        const customerPoint = readCoordinates(root.dataset.customerLat, root.dataset.customerLng);
        const map = createMap(
            document.getElementById('customer-tracking-map'),
            customerPoint,
            null,
            mapMessage
        );
        const routeGuidance = createRoadGuidance(
            map,
            customerPoint,
            document.getElementById('tracking-route-status'),
            document.getElementById('tracking-route-distance'),
            document.getElementById('tracking-route-duration'),
            document.getElementById('tracking-directions')
        );
        const distanceText = document.getElementById('tracking-distance');
        const etaText = document.getElementById('tracking-eta');
        const accuracyText = document.getElementById('tracking-accuracy');
        const lastUpdatedText = document.getElementById('tracking-last-updated');
        const staleStatus = document.getElementById('tracking-stale-status');
        const statusBadge = document.getElementById('tracking-booking-status');
        const timeline = document.getElementById('tracking-timeline');
        let latestLocation = null;
        let latestAgeAtReceive = 0;
        let receivedAt = null;
        let pollingTimer = null;
        let pollInFlight = false;
        let latestIsFinalTripPoint = false;

        function setStatus(status) {
            statusBadge.textContent = STATUS_LABELS[status] || status;
            statusBadge.className = 'badge ' + (
                status === 'completed' ? 'text-bg-success'
                    : status === 'rejected' ? 'text-bg-danger'
                        : status === 'cancelled' ? 'text-bg-secondary'
                            : status === 'pending' ? 'text-bg-warning'
                                : status === 'on_the_way' ? 'text-bg-info'
                                    : 'text-bg-primary'
            );

            if (timeline) {
                const orderedStatuses = ['pending', 'accepted', 'on_the_way', 'in_progress', 'completed'];
                const currentIndex = orderedStatuses.indexOf(status);
                timeline.querySelectorAll('li[data-status]').forEach(function (item) {
                    const itemIndex = orderedStatuses.indexOf(item.dataset.status);
                    item.classList.toggle('is-complete', currentIndex >= 0 && itemIndex <= currentIndex);
                });
            }
        }

        function setStaleIndicator(secondsAgo, stale) {
            const isStale = stale || secondsAgo > 60;
            staleStatus.textContent = isStale ? 'Offline / stale' : 'Location recently updated';
            staleStatus.className = 'badge align-self-start ' + (isStale ? 'text-bg-warning' : 'text-bg-success');
        }

        function renderLocation(location, trail, bookingStatus) {
            if (location) {
                latestLocation = {
                    latitude: Number(location.latitude),
                    longitude: Number(location.longitude)
                };
                latestAgeAtReceive = Math.max(0, Number(location.seconds_ago) || 0);
                receivedAt = Date.now();
                if (map) {
                    map.setTechnicianPosition(latestLocation, true);
                }
                setStaleIndicator(latestAgeAtReceive, Boolean(location.stale));
                if (location.accuracy === null) {
                    accuracyText.textContent = 'Not reported';
                } else {
                    accuracyText.textContent = 'Device reported ' + Number(location.accuracy).toFixed(1)
                        + ' m; accuracy is not guaranteed.';
                }

                if (customerPoint && bookingStatus === 'on_the_way') {
                    const remainingKm = distanceInKilometres(latestLocation, customerPoint);
                    const approximateMinutes = Math.ceil(remainingKm / 25 * 60);
                    distanceText.textContent = remainingKm < 1
                        ? Math.round(remainingKm * 1000) + ' m'
                        : remainingKm.toFixed(2) + ' km';
                    etaText.textContent = 'About ' + approximateMinutes + ' min at 25 km/h';
                } else if (bookingStatus === 'in_progress') {
                    distanceText.textContent = 'Tracking stopped';
                    etaText.textContent = 'Not applicable while work is in progress';
                } else {
                    distanceText.textContent = 'Customer coordinates unavailable';
                    etaText.textContent = 'Approximate arrival is unavailable';
                }
            } else {
                const finalPoint = bookingStatus === 'completed' && trail.length > 0
                    ? trail[trail.length - 1]
                    : null;
                latestIsFinalTripPoint = Boolean(finalPoint);
                distanceText.textContent = finalPoint ? 'Tracking ended' : 'Waiting for location';
                etaText.textContent = finalPoint
                    ? 'Not applicable; this booking is complete'
                    : 'Approximate · waiting for location';
                accuracyText.textContent = 'Not reported';
                if (finalPoint) {
                    latestLocation = {
                        latitude: Number(finalPoint.latitude),
                        longitude: Number(finalPoint.longitude)
                    };
                    latestAgeAtReceive = Math.max(0, Number(finalPoint.seconds_ago) || 0);
                    receivedAt = Date.now();
                    if (map) {
                        map.setTechnicianPosition(latestLocation, false);
                    }
                    const isStale = latestAgeAtReceive > 60;
                    staleStatus.textContent = isStale ? 'Offline / stale' : 'Last trip position';
                    staleStatus.className = 'badge align-self-start '
                        + (isStale ? 'text-bg-warning' : 'text-bg-secondary');
                } else if (!latestLocation) {
                    staleStatus.textContent = 'Waiting for location';
                    staleStatus.className = 'badge align-self-start text-bg-secondary';
                }
            }

            if (map && Array.isArray(trail)) {
                const trailPoints = trail.map(function (point) {
                    return {
                        latitude: Number(point.latitude),
                        longitude: Number(point.longitude)
                    };
                });
                if (latestLocation
                    && (trailPoints.length === 0
                        || trailPoints[trailPoints.length - 1].latitude !== latestLocation.latitude
                        || trailPoints[trailPoints.length - 1].longitude !== latestLocation.longitude)) {
                    trailPoints.push(latestLocation);
                }
                map.setTrail(trailPoints);
            }

            if (bookingStatus === 'on_the_way') {
                routeGuidance.update(latestLocation);
            } else {
                routeGuidance.clear(
                    bookingStatus === 'in_progress'
                        ? 'Road directions stop updating when work begins.'
                        : 'Road directions are available while the technician is On the way.'
                );
            }
        }

        function updateLastUpdated() {
            if (latestLocation === null || receivedAt === null) {
                lastUpdatedText.textContent = 'No location received yet';
                return;
            }
            const secondsAgo = latestAgeAtReceive + (Date.now() - receivedAt) / 1000;
            lastUpdatedText.textContent = Math.floor(secondsAgo) + ' seconds ago';
            if (latestIsFinalTripPoint) {
                const isStale = secondsAgo > 60;
                staleStatus.textContent = isStale ? 'Offline / stale' : 'Last trip position';
                staleStatus.className = 'badge align-self-start '
                    + (isStale ? 'text-bg-warning' : 'text-bg-secondary');
            } else {
                setStaleIndicator(secondsAgo, secondsAgo > 60);
            }
        }

        async function pollLocation() {
            if (pollInFlight) {
                return;
            }
            pollInFlight = true;
            try {
                const response = await fetch(
                    locationUrl + '?booking_id=' + encodeURIComponent(String(bookingId)),
                    { credentials: 'same-origin', cache: 'no-store' }
                );
                const result = await response.json();
                if (!response.ok) {
                    throw new Error(result.error || 'Location could not be loaded.');
                }
                setStatus(result.booking.status);
                renderLocation(result.location, result.trail, result.booking.status);
                if (result.location) {
                    dataMessage.textContent = result.booking.status === 'in_progress'
                        ? 'Location sharing stopped when work began. This is the last reported position.'
                        : result.location.stale
                        ? 'The last position is older than 60 seconds; the technician may be offline or sharing may have stopped.'
                        : 'Location refreshes about every five seconds while the technician shares it.';
                } else {
                    dataMessage.textContent = result.booking.status === 'accepted'
                        ? 'The technician has accepted this job. Location sharing begins when the job is On the way.'
                        : result.booking.status === 'in_progress'
                            ? 'Location sharing stopped when work began. No location was shared during the trip.'
                            : 'Waiting for the technician to share a location.';
                }

                if (['completed', 'rejected', 'cancelled'].includes(result.booking.status)
                    && pollingTimer !== null) {
                    window.clearInterval(pollingTimer);
                    pollingTimer = null;
                    dataMessage.textContent = 'Location polling stopped because this booking has ended.';
                }
            } catch (error) {
                dataMessage.textContent = error.message || 'Location could not be loaded. Booking details remain available.';
            } finally {
                pollInFlight = false;
            }
        }

        updateLastUpdated();
        window.setInterval(updateLastUpdated, 1000);
        pollLocation();
        pollingTimer = window.setInterval(pollLocation, 5000);
    }

    document.addEventListener('DOMContentLoaded', function () {
        displayTechnicianTracking();
        displayCustomerTracking();
    });
}());
