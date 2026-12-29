const ApiService = Shopware.Classes.ApiService;

export default class FibAuditTrailApiService extends ApiService {
    constructor(httpClient, loginService) {
        super(httpClient, loginService, 'fib-audit-trail', 'application/json');
        this.name = 'fibAuditTrailApiService';
    }

    getSettings() {
        return this.get('settings');
    }

    saveSettings(settings) {
        return this.httpClient
            .post('/_action/fib-audit-trail/settings', settings, { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }

    getOptions() {
        return this.get('options');
    }

    get(resource) {
        return this.httpClient
            .get(`/_action/fib-audit-trail/${resource}`, { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }
}
