{{-- メイン・日別・月別画面で共通のJavaScriptヘルパー --}}
<script>
    // ユーザー別カラーパレット（日別・月別グラフで共通）
    const userColors = ['#6366f1', '#10b981', '#f59e0b', '#ec4899', '#8b5cf6', '#06b6d4'];

    // 現在のクエリパラメータを引き継いで、action付きのAPI URLを組み立てる。
    // paramOverrides の値が null のキーはクエリから削除する。
    function buildApiUrl(action, paramOverrides) {
        const currentParams = new URLSearchParams(window.location.search);
        currentParams.set('action', action);
        Object.entries(paramOverrides || {}).forEach(([key, value]) => {
            if (value === null) {
                currentParams.delete(key);
            } else {
                currentParams.set(key, value);
            }
        });
        return '?' + currentParams.toString();
    }

    // JSONを取得し、HTTPエラー時は httpErrorPrefix + ステータスコード の例外を投げる。
    // エラーメッセージの文言は画面ごとに異なるため、呼び出し側で指定して現状を維持する。
    function fetchJson(apiUrl, httpErrorPrefix) {
        return fetch(apiUrl).then(response => {
            if (!response.ok) {
                throw new Error(httpErrorPrefix + response.status);
            }
            return response.json();
        });
    }

    // 読み込みエラー表示（スケルトンを隠し、エラーメッセージを表示する）
    function showLoadingError(err, fallbackMessage) {
        document.getElementById('loading-skeleton').classList.add('hidden');
        document.getElementById('error-container').classList.remove('hidden');
        document.getElementById('error-message').textContent = err.message || fallbackMessage;
    }

    // コンテンツ表示切り替え（スケルトンを隠し、コンテンツを表示する）
    function showContent() {
        document.getElementById('loading-skeleton').classList.add('hidden');
        document.getElementById('content-container').classList.remove('hidden');
    }

    // Chart.js 共通オプション（タイトル文言と軸設定だけ画面ごとに差し替える）
    function chartOptions(titleText, scales) {
        return {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { position: 'bottom' },
                title: { display: true, text: titleText, font: { size: 14, weight: 'bold' } }
            },
            scales: scales
        };
    }

    // ユーザー別テーブル描画（日別・月別で共通）。
    // 先頭列ラベルと、行ラベル・セル値・合計値の取り方だけコールバックで差し替える。
    function renderUserTable(tableConfig) {
        const thead = document.getElementById(tableConfig.headId);
        let headHtml = `<tr><th class="px-3.5 py-2.5 text-left font-bold text-slate-500">${tableConfig.firstColumnLabel}</th>`;
        tableConfig.userKeys.forEach(k => {
            headHtml += `<th class="px-3.5 py-2.5 text-right font-bold text-slate-500">${tableConfig.users[k]}</th>`;
        });
        headHtml += `<th class="px-3.5 py-2.5 text-right font-bold text-slate-700">合計</th></tr>`;
        thead.innerHTML = headHtml;

        const tbody = document.getElementById(tableConfig.bodyId);
        tbody.innerHTML = '';
        tableConfig.rows.forEach(row => {
            const tr = document.createElement('tr');
            tr.className = 'hover:bg-slate-50/50 transition-colors';
            let rowHtml = `<td class="px-3.5 py-2.5 font-semibold text-slate-800">${tableConfig.rowLabel(row)}</td>`;
            tableConfig.userKeys.forEach(k => {
                rowHtml += `<td class="px-3.5 py-2.5 text-right text-slate-600">${tableConfig.cellValue(row, k)} GB</td>`;
            });
            rowHtml += `<td class="px-3.5 py-2.5 text-right font-bold text-indigo-600">${tableConfig.totalValue(row)} GB</td>`;
            tr.innerHTML = rowHtml;
            tbody.appendChild(tr);
        });
    }
</script>
