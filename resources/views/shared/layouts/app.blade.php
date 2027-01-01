<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title', 'Stok Warehouse FG Yamato')</title>
    <link rel="icon" type="image/png" href="{{ asset('logo.png') }}">
    <link rel="shortcut icon" href="{{ asset('favicon.ico') }}">
    
    <!-- Bootstrap 5 CSS -->
    <link href="{{ asset('vendor/bootstrap-5.3.0/dist/css/bootstrap.min.css') }}" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('vendor/bootstrap-icons-1.11.0/font/bootstrap-icons.min.css') }}">
    
    @include('shared.layouts.partials.layout-shell-styles')
    
    @yield('styles')
    <link rel="stylesheet" href="{{ asset('css/application-ui.css') }}?v={{ filemtime(public_path('css/application-ui.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/apple-design.css') }}?v={{ filemtime(public_path('css/apple-design.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/navigation.css') }}?v={{ filemtime(public_path('css/navigation.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/data-select.css') }}?v={{ filemtime(public_path('css/data-select.css')) }}">
    @auth
        <link rel="stylesheet" href="{{ asset('css/stock-opname-notices.css') }}?v={{ filemtime(public_path('css/stock-opname-notices.css')) }}">
    @endauth
</head>
<body class="warehouse-app">
    <a href="#main-content" class="skip-to-content">Lewati navigasi</a>
    @include('shared.layouts.partials.top-navbar')
    <div class="container-fluid">
        <div class="row">
            @include('shared.layouts.partials.sidebar')

            <!-- Main Content -->
            <main class="col-md-10 main-content" id="main-content" tabindex="-1">
                @if (session('success'))
                    <script>
                        document.addEventListener('DOMContentLoaded', function() {
                            if (typeof window.showToast === 'function') {
                                window.showToast("{{ session('success') }}", 'success', { emphasis: true });
                            }
                        });
                    </script>
                @endif

                @if (session('error'))
                    <script>
                        document.addEventListener('DOMContentLoaded', function() {
                            if (typeof window.showToast === 'function') {
                                window.showToast("{{ session('error') }}", 'danger');
                            }
                        });
                    </script>
                @endif

                @yield('content')
            </main>
        </div>
    </div>

    @auth @include('stock-opname.notices') @endauth
    <div id="toast-container" class="toast-container position-fixed bottom-0 start-50 translate-middle-x p-3" style="z-index: 1300;"></div>

    <!-- Bootstrap 5 JS -->
    <script src="{{ asset('vendor/bootstrap-5.3.0/dist/js/bootstrap.bundle.min.js') }}"></script>
    <script src="{{ asset('vendor/sweetalert2-11.26.25/dist/sweetalert2.all.min.js') }}"></script>
    <script src="{{ asset('js/alert-helper.js') }}?v={{ filemtime(public_path('js/alert-helper.js')) }}"></script>
    <script src="{{ asset('js/data-select.js') }}?v={{ filemtime(public_path('js/data-select.js')) }}"></script>
    @include('shared.layouts.partials.layout-shell-scripts')
    <script type="module">
        import {initAccountMenuMotion} from '{{ asset('js/ui-motion.js') }}?v={{ filemtime(public_path('js/ui-motion.js')) }}';
        initAccountMenuMotion();
    </script>
    <script type="module" src="{{ asset('js/excel-download.js') }}?v={{ filemtime(public_path('js/excel-download.js')) }}"></script>
    
    @yield('scripts')
    @if(auth()->check())
<style>[data-access-denied="true"] { display: none !important; }</style>
<script type="application/json" id="action-permissions">@json(app(\App\Services\FeatureAccessService::class)->clientRules(auth()->user()))</script>
        <script type="module" src="{{ asset('js/action-permissions.mjs') }}?v={{ filemtime(public_path('js/action-permissions.mjs')) }}"></script>
        <script src="{{ asset('js/pages/stock-opname-notices.js') }}?v={{ filemtime(public_path('js/pages/stock-opname-notices.js')) }}" defer></script>
    @endif
    @stack('scripts')
</body>
</html>
