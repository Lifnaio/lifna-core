@once
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.6/dist/chart.umd.min.js"></script>
    <script>
        // The line charts behind every monitoring panel: one soft-filled line, or several unfilled, on a 0–max axis.
        window.lifnaCharts = (function() {
            const colours = {
                purple: '#6d28d9',
                blue: '#2563eb',
                fuchsia: '#c026d3',
                emerald: '#10b981',
                red: '#ef4444',
            };

            // Rounds the y-axis ceiling to 1/2/2.5/5 × 10ⁿ so the single top label stays readable.
            function niceMax(value) {
                if (!value || value <= 0) return 1;
                const power = Math.pow(10, Math.floor(Math.log10(value)));
                const step = [1, 2, 2.5, 5, 10].find((s) => value <= s * power);
                return step * power;
            }

            function compact(value, unit) {
                const text = value >= 1000 ? (value / 1000).toLocaleString(undefined, {
                    maximumFractionDigits: 2
                }) + 'k' : value.toLocaleString();
                return unit ? text + ' ' + unit : text;
            }

            function softFill(chart, colour) {
                const area = chart.chartArea;
                if (!area) return 'transparent';
                const gradient = chart.ctx.createLinearGradient(0, area.top, 0, area.bottom);
                gradient.addColorStop(0, colour + '33');
                gradient.addColorStop(1, colour + '00');
                return gradient;
            }

            function lineChart(id, lines, options = {}) {
                const canvas = typeof id === 'string' ? document.getElementById(id) : id;
                if (!canvas) return null;
                const series = JSON.parse(canvas.dataset.series);
                const values = lines.flatMap((line) => series.map(line.value)).filter((v) => v !== null && v !== undefined);
                const max = options.max ?? niceMax(Math.max(0, ...values));
                const format = options.format ?? ((v) => compact(v));

                return new Chart(canvas, {
                    type: 'line',
                    data: {
                        labels: series.map(options.label ?? ((s) => s.date)),
                        datasets: lines.map((line) => ({
                            label: line.label,
                            data: series.map(line.value),
                            borderColor: line.colour,
                            borderWidth: 2,
                            pointRadius: 0,
                            pointHoverRadius: 4,
                            pointHoverBackgroundColor: '#ffffff',
                            pointHoverBorderWidth: 2,
                            tension: 0.35,
                            cubicInterpolationMode: 'monotone',
                            fill: lines.length === 1 ? 'origin' : false,
                            backgroundColor: (context) => softFill(context.chart, line.colour),
                            spanGaps: options.spanGaps ?? true,
                        })),
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        animation: false,
                        interaction: {
                            mode: 'index',
                            intersect: false
                        },
                        layout: {
                            padding: {
                                top: 4
                            }
                        },
                        plugins: {
                            legend: {
                                display: false
                            },
                            tooltip: {
                                backgroundColor: '#ffffff',
                                borderColor: '#e2e5ec',
                                borderWidth: 1,
                                titleColor: '#172033',
                                bodyColor: '#596579',
                                titleFont: {
                                    size: 11,
                                    weight: '600'
                                },
                                bodyFont: {
                                    size: 11
                                },
                                padding: 8,
                                boxWidth: 2,
                                boxHeight: 10,
                                usePointStyle: false,
                                callbacks: {
                                    label: (c) => ' ' + c.dataset.label + ': ' + format(c.parsed.y),
                                },
                            },
                        },
                        scales: {
                            y: {
                                min: 0,
                                max,
                                afterBuildTicks: (axis) => {
                                    const mid = max / 2;
                                    const values = Number.isInteger(mid) || max > 10 ? [0, mid, max] : [0, max];
                                    axis.ticks = values.map((value) => ({
                                        value
                                    }));
                                },
                                ticks: {
                                    color: '#94a3b8',
                                    font: {
                                        size: 10
                                    },
                                    padding: 6,
                                    callback: (v) => format(v),
                                },
                                grid: {
                                    color: '#eef0f4',
                                    drawTicks: false
                                },
                                border: {
                                    display: false,
                                    dash: [3, 3]
                                },
                            },
                            x: {
                                border: {
                                    display: false
                                },
                                ticks: {
                                    display: false,
                                    autoSkip: true,
                                    maxTicksLimit: 32
                                },
                                grid: {
                                    display: false
                                },
                            },
                        },
                    },
                });
            }

            function ready(callback) {
                // Chart.js comes from a CDN script that may still be loading.
                if (typeof Chart === 'undefined') return setTimeout(() => ready(callback), 50);
                callback();
            }

            return {
                colours,
                compact,
                lineChart,
                ready
            };
        })();
    </script>
@endonce
