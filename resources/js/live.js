// DenaGate Live: bundle the official Livewire 4 runtime through Vite.
// Alpine is included by Livewire; do not initialize another copy.
import { Livewire } from '../../vendor/livewire/livewire/dist/livewire.esm';

// Never replay a failed payment: show a standalone recovery page on access/session errors.
Livewire.interceptRequest(({ onError }) => {
    onError(({ response, preventDefault }) => {
        if ([401, 403, 419, 422, 429, 503].includes(response.status)) {
            preventDefault();
            window.location.assign(`/?notice=${response.status}`);
        }
    });
});

// Local, opt-in timing via the official Livewire 4 interceptors. No extra requests.
if (typeof document !== 'undefined' && document.querySelector('meta[name="denagate-live-performance"][content="enabled"]')) {
    const round = value => Math.round(value * 100) / 100;
    const known = new Set(["showSection","getNetworkStatus","selectReportDays","searchServices","clearServiceSearch","nextServices","firstServices","checkServiceExpiries","openService","backToServices","refreshServiceUsage","prepareServiceStatus","confirmServiceStatus","cancelServiceStatus","revealServiceConnection","hideServiceConnection","editServiceLabel","saveServiceLabel","cancelServiceLabel","previewServiceRenewal","createServiceRenewal","prepareRenewalPayment","confirmRenewalPayment","cancelRenewal","nextRecentOrders","previousRecentOrders","buySimilarService","selectPlan","chooseBuilderVolume","chooseBuilderDays","backToBuilderVolume","backToBuilderDays","previewQuote","confirmOrder","openOrder","refreshOrderStatus","prepareWalletPayment","confirmWalletPayment","cancelWalletPayment","backToPlans"]);

    Livewire.interceptAction(({ action, onSend, onFinish }) => {
        const began = performance.now();
        let sent = null;
        onSend(() => { sent = performance.now(); });
        onFinish(() => {
            console.info('denagate_live.action_timing', {
                action: known.has(action.name) ? action.name : 'other',
                queue_ms: sent === null ? null : round(sent - began),
                action_ms: round(performance.now() - began),
            });
        });
    });

    Livewire.interceptRequest(({ onSend, onResponse, onParsed, onFinish }) => {
        let sent = null;
        let received = null;
        let parsed = null;
        let trace = null;
        let status = null;
        onSend(() => { sent = performance.now(); });
        onResponse(({ response }) => {
            received = performance.now();
            status = response.status;
            const id = response.headers.get('X-DenaGate-Perf-Id');
            if (typeof id === 'string' && /^[A-Za-z0-9]{16}$/.test(id)) trace = id;
        });
        onParsed(() => { parsed = performance.now(); });
        onFinish(() => {
            if (sent === null) return;
            console.info('denagate_live.request_timing', {
                trace,
                status,
                response_ms: received === null ? null : round(received - sent),
                parsed_ms: parsed === null ? null : round(parsed - sent),
                request_ms: round(performance.now() - sent),
            });
        });
    });
}

Livewire.start();
