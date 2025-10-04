// BrainByte ERP - Main Application Script
class BrainByteERP {
    constructor() {
        this.currentView = 'dashboard';
        this.currentLanguage = 'ar';
        this.user = null;
        this.token = null;
        this.isOnline = true;
        this.views = {};
        this.currentProductId = null;
        this.charts = {};
        
        this.init();
    }

    init() {
        this.setupEventListeners();
        this.setupServiceWorker();
        this.checkSystemStatus();
        this.setupLanguage();
        this.setupRouter();
        this.setupOfflineDetection();
        
        console.log('🧠 BrainByte ERP Initialized');
    }

    setupEventListeners() {
        // Login form
        document.getElementById('loginForm')?.addEventListener('submit', (e) => {
            e.preventDefault();
            this.handleLogin();
        });

        // Installer form
        document.getElementById('installerForm')?.addEventListener('submit', (e) => {
            e.preventDefault();
            this.handleInstallation();
        });

        // Language toggle
        document.getElementById('toggleLanguage')?.addEventListener('click', (e) => {
            e.preventDefault();
            this.toggleLanguage();
        });

        // Logout
        document.getElementById('logoutBtn')?.addEventListener('click', () => {
            this.handleLogout();
        });

        // Navigation
        document.querySelectorAll('[data-view]').forEach(link => {
            link.addEventListener('click', (e) => {
                e.preventDefault();
                const target = e.currentTarget.getAttribute('href').substring(1);
                this.navigateTo(target);
            });
        });

        // Product management
        document.getElementById('addProductBtn')?.addEventListener('click', () => {
            this.showAddProductModal();
        });

        document.getElementById('generateBarcodeBtn')?.addEventListener('click', () => {
            this.generateBarcode();
        });

        document.getElementById('saveProductBtn')?.addEventListener('click', () => {
            this.saveProduct();
        });

        document.getElementById('refreshDashboard')?.addEventListener('click', () => {
            this.loadDashboardData();
        });

        // Barcode scanner
        document.getElementById('startScannerBtn')?.addEventListener('click', () => {
            this.startBarcodeScanner();
        });

        document.getElementById('stopScannerBtn')?.addEventListener('click', () => {
            this.stopBarcodeScanner();
        });

        // Quick actions
        document.querySelectorAll('[data-action]').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                const action = e.currentTarget.getAttribute('data-action');
                this.handleQuickAction(action);
            });
        });

        // Search and filters
        document.getElementById('productSearch')?.addEventListener('input', this.debounce(() => {
            this.loadProducts();
        }, 300));

        // Keyboard shortcuts
        document.addEventListener('keydown', (e) => this.handleKeyboardShortcuts(e));

        // Window events
        window.addEventListener('online', () => this.updateConnectionStatus(true));
        window.addEventListener('offline', () => this.updateConnectionStatus(false));
        window.addEventListener('hashchange', () => this.handleHashChange());
    }

    async checkSystemStatus() {
        try {
            const response = await this.apiCall('auth.php?action=status');
            
            if (response.success) {
                if (response.data.installed) {
                    this.showLogin();
                } else {
                    this.showInstaller();
                }
            } else {
                this.showInstaller();
            }
        } catch (error) {
            console.error('System status check failed:', error);
            this.showInstaller();
        } finally {
            this.hideLoadingScreen();
        }
    }

    async handleInstallation() {
        const formData = {
            username: document.getElementById('installUsername').value,
            password: document.getElementById('installPassword').value,
            name: document.getElementById('installName').value,
            email: document.getElementById('installEmail').value,
            phone: document.getElementById('installPhone').value
        };

        this.showLoading('جاري تثبيت النظام...');

        try {
            const response = await this.apiCall('installer.php', {
                method: 'POST',
                body: JSON.stringify(formData)
            });

            if (response.success) {
                this.showSuccess('تم تثبيت النظام بنجاح! يمكنك الآن تسجيل الدخول.');
                this.showLogin();
            } else {
                this.showError(response.error);
            }
        } catch (error) {
            this.showError('فشل في تثبيت النظام: ' + error.message);
        } finally {
            this.hideLoading();
        }
    }

    async handleLogin() {
        const username = document.getElementById('username').value;
        const password = document.getElementById('password').value;

        this.showLoading('جاري تسجيل الدخول...');

        try {
            const response = await this.apiCall('auth.php?action=login', {
                method: 'POST',
                body: JSON.stringify({ username, password })
            });

            if (response.success) {
                this.token = response.data.token;
                this.user = response.data.user;
                localStorage.setItem('auth_token', this.token);
                this.showMainApp();
                this.showSuccess(`مرحباً ${this.user.name}!`);
            } else {
                this.showError(response.error);
            }
        } catch (error) {
            this.showError('خطأ في الاتصال بالخادم');
        } finally {
            this.hideLoading();
        }
    }

    async handleLogout() {
        try {
            await this.apiCall('auth.php?action=logout', {
                method: 'POST'
            });
        } catch (error) {
            // Continue with logout even if API call fails
        } finally {
            this.token = null;
            this.user = null;
            localStorage.removeItem('auth_token');
            this.showLogin();
            this.showInfo('تم تسجيل الخروج بنجاح');
        }
    }

    showMainApp() {
        this.hideAllViews();
        document.getElementById('appContainer').classList.remove('d-none');
        document.getElementById('userName').textContent = this.user.name;
        
        // Load initial data
        this.loadDashboardData();
        this.loadProducts();
        this.setupCharts();
    }

    showLogin() {
        this.hideAllViews();
        document.getElementById('view-login').classList.remove('d-none');
        document.getElementById('loginForm').reset();
    }

    showInstaller() {
        this.hideAllViews();
        document.getElementById('view-installer').classList.remove('d-none');
    }

    hideAllViews() {
        document.querySelectorAll('.view').forEach(view => {
            view.classList.add('d-none');
        });
        document.getElementById('appContainer').classList.add('d-none');
    }

    async checkAuth() {
        const savedToken = localStorage.getItem('auth_token');
        if (savedToken) {
            this.token = savedToken;
            try {
                const response = await this.apiCall('auth.php?action=verify');
                if (response.success) {
                    this.user = response.data.user;
                    this.showMainApp();
                    return true;
                }
            } catch (error) {
                console.error('Auth verification failed:', error);
            }
        }
        return false;
    }

    navigateTo(view) {
        // Hide all views
        document.querySelectorAll('.view').forEach(v => v.classList.add('d-none'));
        
        // Show target view
        const targetView = document.getElementById(`view-${view}`);
        if (targetView) {
            targetView.classList.remove('d-none');
            this.currentView = view;
            
            // Update active nav link
            document.querySelectorAll('.nav-link').forEach(link => {
                link.classList.remove('active');
                if (link.getAttribute('href') === `#${view}`) {
                    link.classList.add('active');
                }
            });
            
            // Update URL hash
            window.location.hash = view;
            
            // Load view-specific data
            this.loadViewData(view);
        }
    }

    async loadViewData(view) {
        switch (view) {
            case 'dashboard':
                await this.loadDashboardData();
                break;
            case 'products':
                await this.loadProducts();
                break;
            case 'sales':
                await this.loadSales();
                break;
            // Add more cases for other views
        }
    }

    async loadDashboardData() {
        try {
            const [kpiResponse, chartResponse, salesResponse] = await Promise.all([
                this.apiCall('reports.php?action=kpi'),
                this.apiCall('reports.php?action=chart_data'),
                this.apiCall('sales.php?limit=5')
            ]);

            if (kpiResponse.success) {
                this.updateKPICards(kpiResponse.data);
            }

            if (chartResponse.success) {
                this.updateCharts(chartResponse.data);
            }

            if (salesResponse.success) {
                this.updateRecentSales(salesResponse.data);
            }
        } catch (error) {
            console.error('Error loading dashboard data:', error);
            this.showError('فشل في تحميل بيانات لوحة التحكم');
        }
    }

    updateKPICards(kpiData) {
        const formatCurrency = (amount) => {
            return new Intl.NumberFormat('ar-EG', {
                style: 'currency',
                currency: 'EGP'
            }).format(amount);
        };

        // Update KPI cards
        if (kpiData.total_sales !== undefined) {
            document.querySelector('[data-kpi="total_sales"]').textContent = formatCurrency(kpiData.total_sales);
        }
        if (kpiData.total_products !== undefined) {
            document.querySelector('[data-kpi="products_count"]').textContent = kpiData.total_products.toLocaleString();
        }
        if (kpiData.total_customers !== undefined) {
            document.querySelector('[data-kpi="customers_count"]').textContent = kpiData.total_customers.toLocaleString();
        }
        if (kpiData.total_warehouses !== undefined) {
            document.querySelector('[data-kpi="warehouses_count"]').textContent = kpiData.total_warehouses.toLocaleString();
        }
    }

    setupCharts() {
        // Sales Chart
        const salesCtx = document.getElementById('salesChart');
        if (salesCtx) {
            this.charts.sales = new Chart(salesCtx, {
                type: 'line',
                data: {
                    labels: [],
                    datasets: [{
                        label: 'المبيعات',
                        data: [],
                        borderColor: '#00ff88',
                        backgroundColor: 'rgba(0, 255, 136, 0.1)',
                        borderWidth: 2,
                        tension: 0.4,
                        fill: true
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            display: false
                        }
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            grid: {
                                color: 'rgba(255, 255, 255, 0.1)'
                            },
                            ticks: {
                                color: '#b0b0b0'
                            }
                        },
                        x: {
                            grid: {
                                color: 'rgba(255, 255, 255, 0.1)'
                            },
                            ticks: {
                                color: '#b0b0b0'
                            }
                        }
                    }
                }
            });
        }

        // Products Chart
        const productsCtx = document.getElementById('productsChart');
        if (productsCtx) {
            this.charts.products = new Chart(productsCtx, {
                type: 'doughnut',
                data: {
                    labels: [],
                    datasets: [{
                        data: [],
                        backgroundColor: [
                            '#00ff88',
                            '#8a2be2',
                            '#00ffff',
                            '#ff6b6b',
                            '#ffd93d',
                            '#6c5ce7',
                            '#fd79a8',
                            '#00b894'
                        ],
                        borderWidth: 0
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'bottom',
                            labels: {
                                color: '#b0b0b0',
                                font: {
                                    size: 11
                                }
                            }
                        }
                    }
                }
            });
        }
    }

    updateCharts(data) {
        if (this.charts.sales && data.sales) {
            this.charts.sales.data.labels = data.sales.labels || [];
            this.charts.sales.data.datasets[0].data = data.sales.amounts || [];
            this.charts.sales.update();
        }

        if (this.charts.products && data.products) {
            this.charts.products.data.labels = data.products.labels || [];
            this.charts.products.data.datasets[0].data = data.products.quantities || [];
            this.charts.products.update();
        }
    }

    updateRecentSales(sales) {
        const tbody = document.querySelector('#recentSalesTable tbody');
        if (!tbody) return;

        tbody.innerHTML = '';

        sales.forEach(sale => {
            const row = document.createElement('tr');
            row.innerHTML = `
                <td>${sale.invoice_no}</td>
                <td>${sale.customer_name || 'زائر'}</td>
                <td>${this.formatCurrency(sale.total)}</td>
                <td>${this.formatDate(sale.created_at)}</td>
                <td>
                    <span class="badge ${sale.status === 'completed' ? 'bg-success' : 'bg-warning'}">
                        ${sale.status === 'completed' ? 'مكتمل' : 'معلق'}
                    </span>
                </td>
            `;
            tbody.appendChild(row);
        });
    }

    async loadProducts(page = 1) {
        try {
            const search = document.getElementById('productSearch')?.value || '';
            const category = document.getElementById('categoryFilter')?.value || '';
            const warehouse = document.getElementById('warehouseFilter')?.value || '';

            let url = `products.php?page=${page}&limit=20`;
            if (search) url += `&search=${encodeURIComponent(search)}`;
            if (category) url += `&category_id=${category}`;
            if (warehouse) url += `&warehouse_id=${warehouse}`;

            const response = await this.apiCall(url);

            if (response.success) {
                this.renderProductsTable(response.data.products || response.data);
                this.renderProductsPagination(response.data.pagination);
            }
        } catch (error) {
            console.error('Error loading products:', error);
            this.showError('فشل في تحميل المنتجات');
        }
    }

    renderProductsTable(products) {
        const tbody = document.getElementById('productsTableBody');
        if (!tbody) return;

        tbody.innerHTML = '';

        if (!products || products.length === 0) {
            tbody.innerHTML = `
                <tr>
                    <td colspan="7" class="text-center py-4">
                        <i class="bi bi-inbox display-4 text-muted d-block mb-2"></i>
                        <span class="text-muted">لا توجد منتجات</span>
                    </td>
                </tr>
            `;
            return;
        }

        products.forEach(product => {
            const row = document.createElement('tr');
            row.innerHTML = `
                <td>
                    ${product.image_path ? 
                        `<img src="/api/uploads/${product.image_path}" alt="${product.name_ar}" class="product-thumb">` : 
                        '<div class="product-thumb-placeholder bg-dark rounded d-flex align-items-center justify-content-center" style="width: 40px; height: 40px;">'
                        + '<i class="bi bi-image text-muted"></i></div>'
                    }
                </td>
                <td>
                    <div class="fw-bold">${product.name_ar}</div>
                    ${product.name_en ? `<small class="text-muted">${product.name_en}</small>` : ''}
                </td>
                <td>
                    <code>${product.sku}</code>
                </td>
                <td>
                    ${product.barcode ? 
                        `<small class="text-muted font-monospace">${product.barcode}</small>` : 
                        '<span class="text-muted">-</span>'
                    }
                </td>
                <td>
                    <span class="fw-bold text-success">${this.formatCurrency(product.sale_price)}</span>
                </td>
                <td>
                    <span class="badge ${product.total_stock > (product.min_stock || 0) ? 'bg-success' : 'bg-warning'}">
                        ${product.total_stock || 0}
                    </span>
                </td>
                <td>
                    <div class="btn-group btn-group-sm">
                        <button class="btn btn-outline-primary" onclick="app.editProduct(${product.id})">
                            <i class="bi bi-pencil"></i>
                        </button>
                        <button class="btn btn-outline-danger" onclick="app.deleteProduct(${product.id})">
                            <i class="bi bi-trash"></i>
                        </button>
                    </div>
                </td>
            `;
            tbody.appendChild(row);
        });
    }

    renderProductsPagination(pagination) {
        const container = document.getElementById('productsPagination');
        if (!container || !pagination) return;

        const { current_page, total_pages, has_previous, has_next } = pagination;

        container.innerHTML = '';

        // Previous button
        const prevLi = document.createElement('li');
        prevLi.className = `page-item ${!has_previous ? 'disabled' : ''}`;
        prevLi.innerHTML = `
            <a class="page-link" href="#" onclick="app.loadProducts(${current_page - 1}); return false;">
                <i class="bi bi-chevron-right"></i>
            </a>
        `;
        container.appendChild(prevLi);

        // Page numbers
        for (let i = 1; i <= total_pages; i++) {
            const li = document.createElement('li');
            li.className = `page-item ${i === current_page ? 'active' : ''}`;
            li.innerHTML = `
                <a class="page-link" href="#" onclick="app.loadProducts(${i}); return false;">${i}</a>
            `;
            container.appendChild(li);
        }

        // Next button
        const nextLi = document.createElement('li');
        nextLi.className = `page-item ${!has_next ? 'disabled' : ''}`;
        nextLi.innerHTML = `
            <a class="page-link" href="#" onclick="app.loadProducts(${current_page + 1}); return false;">
                <i class="bi bi-chevron-left"></i>
            </a>
        `;
        container.appendChild(nextLi);
    }

    showAddProductModal() {
        this.currentProductId = null;
        document.getElementById('modalFormTitle').textContent = 'إضافة منتج جديد';
        document.getElementById('productForm').reset();
        
        const modal = new bootstrap.Modal(document.getElementById('modalForm'));
        modal.show();
    }

    editProduct(productId) {
        this.currentProductId = productId;
        
        // In a real implementation, you would fetch the product data
        document.getElementById('modalFormTitle').textContent = 'تعديل المنتج';
        
        const modal = new bootstrap.Modal(document.getElementById('modalForm'));
        modal.show();
        
        this.showInfo('وظيفة التعديل قيد التطوير');
    }

    async deleteProduct(productId) {
        const confirmed = await this.showConfirm(
            'حذف المنتج',
            'هل أنت متأكد من حذف هذا المنتج؟ لا يمكن التراجع عن هذا الإجراء.'
        );

        if (confirmed) {
            try {
                const response = await this.apiCall(`products.php?id=${productId}`, {
                    method: 'DELETE'
                });

                if (response.success) {
                    this.showSuccess('تم حذف المنتج بنجاح');
                    this.loadProducts();
                } else {
                    this.showError(response.error);
                }
            } catch (error) {
                this.showError('فشل في حذف المنتج');
            }
        }
    }

    generateBarcode() {
        const barcodeInput = document.querySelector('input[name="barcode"]');
        const skuInput = document.querySelector('input[name="sku"]');
        
        let baseCode = skuInput.value || 'PROD';
        const timestamp = Date.now().toString().slice(-6);
        const random = Math.random().toString(36).substring(2, 6).toUpperCase();
        
        barcodeInput.value = `${baseCode}-${timestamp}-${random}`;
    }

    async saveProduct() {
        const form = document.getElementById('productForm');
        const formData = new FormData(form);
        
        const data = {
            sku: formData.get('sku'),
            barcode: formData.get('barcode'),
            name_ar: formData.get('name_ar'),
            name_en: formData.get('name_en'),
            purchase_price: parseFloat(formData.get('purchase_price')) || 0,
            sale_price: parseFloat(formData.get('sale_price')),
            category_id: formData.get('category_id') || null,
            unit: formData.get('unit'),
            description_ar: formData.get('description_ar'),
            min_stock: parseInt(formData.get('min_stock')) || 0
        };

        try {
            const url = this.currentProductId ? 
                `products.php?id=${this.currentProductId}` : 'products.php';
            
            const method = this.currentProductId ? 'PUT' : 'POST';

            const response = await this.apiCall(url, {
                method: method,
                body: JSON.stringify(data)
            });

            if (response.success) {
                bootstrap.Modal.getInstance(document.getElementById('modalForm')).hide();
                this.showSuccess(
                    this.currentProductId ? 'تم تحديث المنتج بنجاح' : 'تم إنشاء المنتج بنجاح'
                );
                this.loadProducts();
            } else {
                this.showError(response.error);
            }
        } catch (error) {
            this.showError('فشل في حفظ المنتج');
        }
    }

    async startBarcodeScanner() {
        const video = document.getElementById('barcodeVideo');
        const canvas = document.getElementById('barcodeCanvas');
        const startBtn = document.getElementById('startScannerBtn');
        const stopBtn = document.getElementById('stopScannerBtn');
        const resultDiv = document.getElementById('scannerResult');

        try {
            const stream = await navigator.mediaDevices.getUserMedia({ 
                video: { facingMode: 'environment' } 
            });
            
            video.srcObject = stream;
            video.classList.remove('d-none');
            startBtn.classList.add('d-none');
            stopBtn.classList.remove('d-none');
            resultDiv.classList.add('d-none');

            const codeReader = new ZXing.BrowserMultiFormatReader();
            
            codeReader.decodeFromVideoDevice(null, video, (result, err) => {
                if (result) {
                    this.stopBarcodeScanner();
                    resultDiv.innerHTML = `
                        <i class="bi bi-check-circle text-success"></i>
                        تم مسح الباركود: <strong>${result.text}</strong>
                    `;
                    resultDiv.classList.remove('d-none', 'alert-info');
                    resultDiv.classList.add('alert-success');
                    
                    // Set the barcode value in the form
                    document.querySelector('input[name="barcode"]').value = result.text;
                }
                
                if (err && !(err instanceof ZXing.NotFoundException)) {
                    console.error('Barcode scanning error:', err);
                }
            });

            this.currentScanner = { codeReader, stream };

        } catch (error) {
            console.error('Error starting barcode scanner:', error);
            this.showError('فشل في تشغيل الكاميرا. تأكد من السماح باستخدام الكاميرا.');
        }
    }

    stopBarcodeScanner() {
        if (this.currentScanner) {
            this.currentScanner.codeReader.reset();
            this.currentScanner.stream.getTracks().forEach(track => track.stop());
            this.currentScanner = null;
        }

        const video = document.getElementById('barcodeVideo');
        const startBtn = document.getElementById('startScannerBtn');
        const stopBtn = document.getElementById('stopScannerBtn');

        video.classList.add('d-none');
        startBtn.classList.remove('d-none');
        stopBtn.classList.add('d-none');
    }

    handleQuickAction(action) {
        switch (action) {
            case 'quick-sale':
                this.navigateTo('sales');
                break;
            case 'add-product':
                this.showAddProductModal();
                break;
            case 'add-customer':
                this.navigateTo('customers');
                break;
            case 'quick-report':
                this.navigateTo('reports');
                break;
        }
        
        // Close modal if open
        const modal = bootstrap.Modal.getInstance(document.getElementById('modalQuickActions'));
        if (modal) modal.hide();
    }

    handleKeyboardShortcuts(e) {
        if ((e.ctrlKey || e.metaKey) && !e.altKey) {
            switch (e.key) {
                case 'i':
                    e.preventDefault();
                    this.navigateTo('sales');
                    break;
                case 'k':
                    e.preventDefault();
                    document.getElementById('productSearch')?.focus();
                    break;
                case 's':
                    e.preventDefault();
                    if (document.getElementById('saveProductBtn')) {
                        document.getElementById('saveProductBtn').click();
                    }
                    break;
                case '/':
                    e.preventDefault();
                    this.showHelp();
                    break;
            }
        }
    }

    handleHashChange() {
        const hash = window.location.hash.substring(1) || 'dashboard';
        if (hash !== this.currentView) {
            this.navigateTo(hash);
        }
    }

    setupLanguage() {
        this.currentLanguage = localStorage.getItem('language') || 'ar';
        this.applyLanguage();
    }

    toggleLanguage() {
        this.currentLanguage = this.currentLanguage === 'ar' ? 'en' : 'ar';
        localStorage.setItem('language', this.currentLanguage);
        this.applyLanguage();
    }

    applyLanguage() {
        const isRTL = this.currentLanguage === 'ar';
        document.documentElement.dir = isRTL ? 'rtl' : 'ltr';
        document.documentElement.lang = this.currentLanguage;
        
        // Update toggle button text
        const toggleBtn = document.getElementById('toggleLanguage');
        if (toggleBtn) {
            toggleBtn.innerHTML = isRTL ? 
                '<i class="bi bi-translate"></i> English' : 
                '<i class="bi bi-translate"></i> العربية';
        }
        
        // Update connection text
        const connectionText = document.querySelector('.connection-text');
        if (connectionText) {
            connectionText.textContent = this.isOnline ? 
                (isRTL ? 'متصل' : 'Online') : 
                (isRTL ? 'غير متصل' : 'Offline');
        }
        
        this.updateTranslations();
    }

    updateTranslations() {
        const translations = {
            'ar': {
                'dashboard': 'لوحة التحكم',
                'products': 'المنتجات',
                'sales': 'المبيعات',
                'customers': 'العملاء',
                'warehouses': 'المخازن',
                'reports': 'التقارير',
                'users': 'المستخدمين'
            },
            'en': {
                'dashboard': 'Dashboard',
                'products': 'Products',
                'sales': 'Sales',
                'customers': 'Customers',
                'warehouses': 'Warehouses',
                'reports': 'Reports',
                'users': 'Users'
            }
        };

        const lang = translations[this.currentLanguage];
        Object.keys(lang).forEach(key => {
            const elements = document.querySelectorAll(`[data-translate="${key}"]`);
            elements.forEach(el => {
                el.textContent = lang[key];
            });
        });
    }

    setupOfflineDetection() {
        this.updateConnectionStatus(navigator.onLine);
    }

    updateConnectionStatus(online) {
        this.isOnline = online;
        const badge = document.getElementById('connectionBadge');
        
        if (!badge) return;

        if (online) {
            badge.innerHTML = '<i class="bi bi-wifi"></i> <span class="connection-text">متصل</span>';
            badge.className = 'badge bg-success me-2';
        } else {
            badge.innerHTML = '<i class="bi bi-wifi-off"></i> <span class="connection-text">غير متصل</span>';
            badge.className = 'badge bg-danger me-2 offline';
        }
    }

    setupServiceWorker() {
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.register('/service-worker.js')
                .then(registration => {
                    console.log('Service Worker registered:', registration);
                })
                .catch(error => {
                    console.log('Service Worker registration failed:', error);
                });
        }
    }

    setupRouter() {
        // Initial route
        const initialHash = window.location.hash.substring(1) || 'dashboard';
        this.navigateTo(initialHash);
    }

    // API Call wrapper
    async apiCall(endpoint, options = {}) {
        const baseUrl = '/api/';
        const url = baseUrl + endpoint;
        
        const defaultOptions = {
            headers: {
                'Content-Type': 'application/json',
                ...(this.token && { 'Authorization': `Bearer ${this.token}` })
            }
        };

        const config = { ...defaultOptions, ...options };
        
        // Handle FormData (for file uploads)
        if (options.body instanceof FormData) {
            delete config.headers['Content-Type'];
        } else if (typeof options.body === 'object' && !(options.body instanceof FormData)) {
            config.body = JSON.stringify(options.body);
        }

        try {
            const response = await fetch(url, config);
            
            if (!response.ok) {
                throw new Error(`HTTP error! status: ${response.status}`);
            }
            
            const data = await response.json();
            return data;
            
        } catch (error) {
            if (!this.isOnline) {
                // Try to get from cache when offline
                const cached = await this.getCachedData(endpoint);
                if (cached) return cached;
            }
            throw error;
        }
    }

    async getCachedData(key) {
        // Simple caching mechanism - in a real app, you'd use more sophisticated caching
        try {
            const cached = localStorage.getItem(`cache_${key}`);
            if (cached) {
                return JSON.parse(cached);
            }
        } catch (error) {
            console.error('Cache read error:', error);
        }
        return null;
    }

    // Utility functions
    debounce(func, wait) {
        let timeout;
        return function executedFunction(...args) {
            const later = () => {
                clearTimeout(timeout);
                func(...args);
            };
            clearTimeout(timeout);
            timeout = setTimeout(later, wait);
        };
    }

    formatCurrency(amount) {
        return new Intl.NumberFormat('ar-EG', {
            style: 'currency',
            currency: 'EGP'
        }).format(amount);
    }

    formatDate(dateString) {
        return new Date(dateString).toLocaleDateString('ar-EG');
    }

    // UI Feedback methods
    showLoading(message = 'جاري التحميل...') {
        // You could implement a loading spinner here
        console.log('Loading:', message);
    }

    hideLoading() {
        // Hide loading spinner
    }

    hideLoadingScreen() {
        document.getElementById('loadingScreen').style.display = 'none';
    }

    showSuccess(message) {
        this.showToast(message, 'success');
    }

    showError(message) {
        this.showToast(message, 'error');
    }

    showInfo(message) {
        this.showToast(message, 'info');
    }

    showWarning(message) {
        this.showToast(message, 'warning');
    }

    showToast(message, type = 'info') {
        const toastId = 'toast-' + Date.now();
        const toastHtml = `
            <div id="${toastId}" class="toast align-items-center text-bg-${type === 'error' ? 'danger' : type} border-0" role="alert">
                <div class="d-flex">
                    <div class="toast-body">
                        <i class="bi bi-${this.getToastIcon(type)} me-2"></i>
                        ${message}
                    </div>
                    <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
                </div>
            </div>
        `;

        const container = document.querySelector('.toast-container');
        container.insertAdjacentHTML('beforeend', toastHtml);

        const toastElement = document.getElementById(toastId);
        const toast = new bootstrap.Toast(toastElement, {
            autohide: true,
            delay: 5000
        });
        toast.show();

        // Remove element after hide
        toastElement.addEventListener('hidden.bs.toast', () => {
            toastElement.remove();
        });
    }

    getToastIcon(type) {
        const icons = {
            success: 'check-circle',
            error: 'exclamation-triangle',
            warning: 'exclamation-triangle',
            info: 'info-circle'
        };
        return icons[type] || 'info-circle';
    }

    async showConfirm(title, message) {
        return new Promise((resolve) => {
            const modal = new bootstrap.Modal(document.getElementById('modalConfirm'));
            
            document.getElementById('confirmModalTitle').textContent = title;
            document.getElementById('confirmModalMessage').textContent = message;
            
            const confirmBtn = document.getElementById('confirmActionBtn');
            const handler = () => {
                confirmBtn.removeEventListener('click', handler);
                modal.hide();
                resolve(true);
            };
            
            confirmBtn.addEventListener('click', handler);
            
            modal.show();
            
            // Handle cancel
            modal._element.addEventListener('hidden.bs.modal', () => {
                confirmBtn.removeEventListener('click', handler);
                resolve(false);
            }, { once: true });
        });
    }

    showHelp() {
        this.showInfo('اختصارات لوحة المفاتيح: Ctrl+I (فاتورة جديدة), Ctrl+K (بحث), Ctrl+S (حفظ), Ctrl+/ (مساعدة)');
    }
}

// Initialize the application when DOM is loaded
document.addEventListener('DOMContentLoaded', () => {
    window.app = new BrainByteERP();
});

// Service Worker for PWA
if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/service-worker.js')
            .then((registration) => {
                console.log('SW registered: ', registration);
            })
            .catch((registrationError) => {
                console.log('SW registration failed: ', registrationError);
            });
    });
}