(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        const button = document.getElementById('use-current-location');
        const latitudeInput = document.getElementById('customer_lat');
        const longitudeInput = document.getElementById('customer_lng');
        const feedback = document.getElementById('booking-location-feedback');
        if (!button || !latitudeInput || !longitudeInput || !feedback) {
            return;
        }

        button.addEventListener('click', function () {
            if (!navigator.geolocation) {
                feedback.textContent = 'This browser does not provide geolocation. You can enter both coordinates manually.';
                feedback.classList.add('text-danger');
                return;
            }

            button.disabled = true;
            feedback.classList.remove('text-danger');
            feedback.textContent = 'Waiting for the browser to provide your location…';
            try {
                navigator.geolocation.getCurrentPosition(
                    function (position) {
                        const latitude = position.coords.latitude;
                        const longitude = position.coords.longitude;
                        if (!Number.isFinite(latitude) || !Number.isFinite(longitude)
                            || latitude < -90 || latitude > 90 || longitude < -180 || longitude > 180) {
                            feedback.textContent = 'The browser returned invalid coordinates. Enter both coordinates manually.';
                            feedback.classList.add('text-danger');
                            button.disabled = false;
                            return;
                        }

                        latitudeInput.value = latitude.toFixed(7);
                        longitudeInput.value = longitude.toFixed(7);
                        const accuracy = position.coords.accuracy;
                        feedback.textContent = Number.isFinite(accuracy)
                            ? 'Coordinates filled. Device-reported accuracy: ' + accuracy.toFixed(1) + ' m; it is not guaranteed.'
                            : 'Coordinates filled. Device accuracy was not reported.';
                        button.disabled = false;
                    },
                    function (error) {
                        if (error.code === 1) {
                            feedback.textContent = 'Location permission was denied. Allow it in browser settings or enter coordinates manually.';
                        } else if (error.code === 2) {
                            feedback.textContent = 'The device could not determine a location. Enter coordinates manually.';
                        } else if (error.code === 3) {
                            feedback.textContent = 'The location request timed out. Try again or enter coordinates manually.';
                        } else {
                            feedback.textContent = 'An unexpected geolocation error occurred. Enter coordinates manually.';
                        }
                        feedback.classList.add('text-danger');
                        button.disabled = false;
                    },
                    {
                        enableHighAccuracy: true,
                        maximumAge: 0,
                        timeout: 15000
                    }
                );
            } catch (error) {
                feedback.textContent = 'The browser could not start geolocation. Enter coordinates manually.';
                feedback.classList.add('text-danger');
                button.disabled = false;
            }
        });
    });
}());
