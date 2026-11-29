(() => {
    'use strict';

    const form = document.getElementById('technician-search-form');
    const category = document.getElementById('category_id');
    const button = document.getElementById('find-nearby-button');
    const status = document.getElementById('nearby-search-status');
    const useCurrentLocation = document.getElementById('use-current-location');
    const latitudeInput = document.getElementById('origin-latitude');
    const longitudeInput = document.getElementById('origin-longitude');

    if (!form || !category || !button || !status || !useCurrentLocation
        || !latitudeInput || !longitudeInput) {
        return;
    }

    if (!navigator.geolocation) {
        status.textContent = 'Your browser does not support location. You can still choose an area above.';
        return;
    }

    button.disabled = false;
    button.addEventListener('click', () => {
        if (!form.reportValidity()) {
            return;
        }

        button.disabled = true;
        button.textContent = 'Getting your location...';
        status.textContent = 'Waiting for location permission and a position...';
        status.classList.remove('text-danger');

        navigator.geolocation.getCurrentPosition(
            (position) => {
                latitudeInput.value = position.coords.latitude.toFixed(7);
                longitudeInput.value = position.coords.longitude.toFixed(7);
                useCurrentLocation.value = '1';
                status.textContent = 'Location found. Searching for nearby technicians...';
                form.requestSubmit();
            },
            (error) => {
                useCurrentLocation.value = '0';
                latitudeInput.value = '';
                longitudeInput.value = '';
                button.disabled = false;
                button.textContent = 'Use my current location';
                status.classList.add('text-danger');

                if (error.code === error.PERMISSION_DENIED) {
                    status.textContent = 'Location permission was denied. Allow location access or choose your area manually.';
                } else if (error.code === error.POSITION_UNAVAILABLE) {
                    status.textContent = 'Your location is unavailable right now. Choose your area manually and try again later.';
                } else if (error.code === error.TIMEOUT) {
                    status.textContent = 'Finding your location timed out. Choose your area manually or try again.';
                } else {
                    status.textContent = 'Your location could not be found. Choose your area manually or try again.';
                }
            },
            {
                enableHighAccuracy: true,
                maximumAge: 30000,
                timeout: 15000,
            }
        );
    });
})();
