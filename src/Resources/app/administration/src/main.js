import './module/fib-audit-trail';
import './override/sw-product-detail';
import './override/sw-customer-detail';
import './override/sw-order-detail';
import './override/sw-category-detail';
import './override/sw-dashboard-index';

import FibAuditTrailApiService from './core/service/api/fib-audit-trail.api.service';

Shopware.Application.addServiceProvider('fibAuditTrailApiService', (container) => {
    return new FibAuditTrailApiService(
        Shopware.Application.getContainer('init').httpClient,
        container.loginService,
    );
});
