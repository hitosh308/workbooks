(() => {
    const form = document.querySelector('[data-max-reservation-days]');
    if (!form) {
        return;
    }
    const start = form.elements.from;
    const end = form.elements.to;
    const initialMin = start.min;
    const initialMax = start.max;
    const dayMilliseconds = 86400000;
    const maxDays = Number(form.dataset.maxReservationDays);

    const updateEndDateBounds = () => {
        end.min = start.value || initialMin;
        if (Number.isFinite(start.valueAsNumber)) {
            const lastDay = new Date(start.valueAsNumber + (maxDays - 1) * dayMilliseconds);
            end.max = lastDay.getUTCFullYear() > 9999 ? initialMax : lastDay.toISOString().slice(0, 10);
        } else {
            end.max = initialMax;
        }
    };

    start.addEventListener('input', updateEndDateBounds);
    updateEndDateBounds();
})();
