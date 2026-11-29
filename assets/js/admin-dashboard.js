(() => {
    'use strict';

    const dataElement = document.getElementById('admin-chart-data');
    if (!dataElement) {
        return;
    }

    const showChartError = (canvasId, message) => {
        const canvas = document.getElementById(canvasId);
        const parent = canvas ? canvas.parentElement : null;
        if (!parent) {
            return;
        }
        canvas.remove();
        const notice = document.createElement('p');
        notice.className = 'small text-danger mb-0';
        notice.setAttribute('role', 'status');
        notice.textContent = message;
        parent.append(notice);
    };

    if (!window.Chart) {
        ['bookings-by-category', 'bookings-by-status', 'monthly-bookings'].forEach((id) => {
            showChartError(id, 'The chart library could not be loaded.');
        });
        return;
    }

    let data;
    try {
        data = JSON.parse(dataElement.textContent);
    } catch {
        ['bookings-by-category', 'bookings-by-status', 'monthly-bookings'].forEach((id) => {
            showChartError(id, 'Chart data could not be read.');
        });
        return;
    }

    const palette = ['#145da0', '#198754', '#dc3545', '#f0ad4e', '#6f42c1', '#0dcaf0', '#fd7e14'];
    const categoryCanvas = document.getElementById('bookings-by-category');
    const statusCanvas = document.getElementById('bookings-by-status');
    const monthCanvas = document.getElementById('monthly-bookings');

    if (categoryCanvas) {
        new window.Chart(categoryCanvas, {
            type: 'bar',
            data: {
                labels: data.categories.labels,
                datasets: [{
                    label: 'Bookings',
                    data: data.categories.counts,
                    backgroundColor: '#145da0',
                    borderRadius: 5,
                }],
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                scales: { x: { beginAtZero: true, ticks: { precision: 0 } } },
                plugins: { legend: { display: false } },
            },
        });
    }

    if (statusCanvas) {
        new window.Chart(statusCanvas, {
            type: 'doughnut',
            data: {
                labels: data.statuses.labels,
                datasets: [{
                    data: data.statuses.counts,
                    backgroundColor: palette,
                    borderWidth: 1,
                }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { position: 'bottom' } },
            },
        });
    }

    if (monthCanvas) {
        new window.Chart(monthCanvas, {
            type: 'line',
            data: {
                labels: data.months.labels,
                datasets: [{
                    label: 'Bookings',
                    data: data.months.counts,
                    borderColor: '#145da0',
                    backgroundColor: 'rgba(20, 93, 160, 0.12)',
                    fill: true,
                    tension: 0.25,
                }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: { y: { beginAtZero: true, ticks: { precision: 0 } } },
            },
        });
    }
})();
