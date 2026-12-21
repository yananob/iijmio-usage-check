<!DOCTYPE html>
<html lang="ja" class="h-full bg-slate-50">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>IIJmio Usage Checker - 月別グラフ</title>
    @include('pwa-head')
    <!-- Tailwind CSS CDN -->
    <script src="https://cdn.tailwindcss.com"></script>
    <!-- Chart.js CDN -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
</head>
<body class="h-full text-slate-800 font-sans antialiased">
    <div class="min-h-screen py-3 sm:py-6 px-3 sm:px-6 lg:px-8 flex flex-col justify-between">
        <div class="max-w-4xl w-full mx-auto bg-white rounded-2xl shadow-md border border-slate-100 overflow-hidden mb-4">
            <!-- Navigation Header -->
            @include('nav')

            <div class="p-4 sm:p-6 space-y-5">
                <!-- Transition Banner to Daily View -->
                <div class="flex flex-col sm:flex-row items-center justify-between gap-3 p-3.5 bg-indigo-50 border border-indigo-100 rounded-xl">
                    <div class="text-xs sm:text-sm font-medium text-indigo-900">
                        月ごとの個人別利用量グラフを表示しています。日ごとの詳細を見るには日別画面へお進みください。
                    </div>
                    <a href="?page=daily" class="shrink-0 inline-flex items-center gap-1.5 px-3 py-1.5 bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs rounded-lg transition active:scale-95 shadow-sm">
                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M11 17l-5-5m0 0l5-5m-5 5h12" />
                        </svg>
                        日別画面へ
                    </a>
                </div>

                <!-- Loading Skeleton -->
                <div id="loading-skeleton" class="space-y-4 animate-pulse">
                    <div class="h-8 bg-slate-200 rounded-lg w-1/3"></div>
                    <div class="h-80 bg-slate-100 rounded-2xl"></div>
                </div>

                <!-- Error Container -->
                <div id="error-container" class="hidden p-4 bg-rose-50 border border-rose-200 text-rose-800 rounded-xl">
                    <div class="flex items-center gap-3">
                        <svg class="w-5 h-5 text-rose-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                        </svg>
                        <div>
                            <h3 class="font-bold text-sm">履歴データの読み込みに失敗しました</h3>
                            <p class="text-xs mt-0.5" id="error-message">通信エラーが発生しました。</p>
                        </div>
                    </div>
                </div>

                <!-- Content Container -->
                <div id="content-container" class="hidden space-y-5">
                    <div class="bg-slate-50/60 p-4 sm:p-5 rounded-2xl border border-slate-100 space-y-4">
                        <div class="flex items-center justify-between border-b border-slate-200/60 pb-2.5">
                            <h2 class="text-base font-extrabold text-slate-800">月別・個人別使用量 (GB)</h2>
                        </div>
                        <div class="relative h-72 sm:h-80">
                            <canvas id="monthlyChart"></canvas>
                        </div>
                    </div>

                    <!-- History Table -->
                    <div class="bg-slate-50/60 p-4 sm:p-5 rounded-2xl border border-slate-100 space-y-3">
                        <h3 class="text-sm font-extrabold text-slate-800">月別使用量 集計テーブル</h3>
                        <div class="overflow-x-auto border border-slate-200/80 rounded-xl bg-white shadow-sm">
                            <table class="min-w-full divide-y divide-slate-200 text-xs sm:text-sm">
                                <thead class="bg-slate-50" id="monthly-table-head">
                                </thead>
                                <tbody id="monthly-table-body" class="divide-y divide-slate-200">
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    @include('common-scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            fetchJson(buildApiUrl('api_history'), 'HTTP ')
                .then(data => {
                    renderMonthlyChart(data);
                })
                .catch(err => {
                    showLoadingError(err, '読み込み失敗');
                });
        });

        function renderMonthlyChart(data) {
            showContent();

            const users = data.users || {};
            const userKeys = Object.keys(users);
            const monthlyData = data.monthly || [];

            const labels = monthlyData.map(d => d.month);

            const datasets = userKeys.map((key, idx) => {
                return {
                    label: users[key] || key,
                    data: monthlyData.map(d => d.usages[key] || 0),
                    backgroundColor: userColors[idx % userColors.length],
                    borderRadius: 4
                };
            });

            const ctx = document.getElementById('monthlyChart').getContext('2d');
            new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: labels,
                    datasets: datasets
                },
                options: chartOptions('月別データ使用量 (GB)', {
                    x: { stacked: true },
                    y: { stacked: true, beginAtZero: true }
                })
            });

            // Table rendering
            renderUserTable({
                headId: 'monthly-table-head',
                bodyId: 'monthly-table-body',
                firstColumnLabel: '年月',
                users: users,
                userKeys: userKeys,
                rows: monthlyData.slice().reverse(),
                rowLabel: row => row.month,
                cellValue: (row, k) => row.usages[k] ?? 0,
                totalValue: row => row.total
            });
        }
    </script>
</body>
</html>
