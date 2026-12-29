<?php
require_once __DIR__ . '/../../core/auth.php';
requireAuth();
requirePermission('bandeja');
$agente = getAgenteInfo();
$nombre_agente = $agente['nombre_completo'] ?? 'Usuario';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Centro de Mensajes | CRM STARFI</title>
    <link rel="icon" href="../../docs/identidad_visual/logos/isologo.ico" type="image/x-icon">
    <!-- CSS Local de Bootstrap -->
    <link href="../../assets/css/bootstrap.min.css" rel="stylesheet">
    <!-- Iconos de Bootstrap (Local) -->
    <link rel="stylesheet" href="../../assets/icons/bootstrap-icons/font/bootstrap-icons.min.css">
    <!-- Tema Global STARFI -->
    <link href="../../assets/css/starfi_theme.css?v=<?= @filemtime(__DIR__ . '/../../assets/css/starfi_theme.css') ?: 1 ?>" rel="stylesheet">

    <!-- FontAwesome 6 (Local) -->
    <link rel="stylesheet" href="../../assets/vendor/fontawesome/css/all.min.css">
    <link rel="stylesheet" href="../../css/styles.css?v=<?= @filemtime(__DIR__ . '/../../css/styles.css') ?: 1 ?>">
    <!-- Emojis Nativos (Sin dependencias externas) -->
    <style>
        /* Modernización Premium Bandeja Omnicanal */
        .chats-panel {
            background-color: #F8FAFC !important;
            border-right: 1px solid #E2E8F0 !important;
        }
        .chats-header {
            background-color: #ffffff !important;
            padding: 20px !important;
            border-bottom: 1px solid #E2E8F0 !important;
        }
        .chats-header h2 {
            font-size: 1.25rem !important;
            font-weight: 700 !important;
            color: var(--starfi-dark) !important;
        }
        .tabs {
            display: flex !important;
            gap: 4px !important;
            overflow-x: auto !important;
            white-space: nowrap !important;
            padding-bottom: 4px !important;
            scrollbar-width: thin;
        }
        .tabs::-webkit-scrollbar {
            height: 3px;
        }
        .tabs::-webkit-scrollbar-thumb {
            background-color: #CBD5E1;
            border-radius: 4px;
        }
        .tabs .tab {
            font-weight: 600 !important;
            color: #64748B !important;
            border-radius: 20px !important;
            padding: 5px 12px !important;
            font-size: 0.8rem !important;
            transition: all 0.2s ease !important;
            border: none !important;
            background: transparent !important;
            flex-shrink: 0 !important;
        }
        .tabs .tab.active {
            background-color: rgba(232, 91, 20, 0.1) !important;
            color: var(--primary) !important;
        }
        .tabs .tab:hover:not(.active) {
            background-color: #F1F5F9 !important;
        }
        
        .search-bar {
            background-color: #F1F5F9 !important;
            border-radius: 30px !important;
            padding: 8px 16px !important;
            border: 1px solid transparent !important;
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .search-bar:focus-within {
            background-color: #ffffff !important;
            border-color: var(--primary) !important;
            box-shadow: 0 0 0 4px rgba(232, 91, 20, 0.1);
        }
        .search-bar i {
            color: #64748B;
            font-size: 0.9rem;
        }
        .search-bar input {
            border: none !important;
            background: transparent !important;
            outline: none !important;
            width: 100%;
            font-size: 0.9rem;
            color: #1E293B;
        }
        .search-bar input::placeholder {
            color: #94A3B8;
        }

        /* Conversation list items */
        .chat-item {
            border-radius: 12px !important;
            margin: 8px 12px !important;
            padding: 12px 16px !important;
            transition: all 0.2s ease !important;
            border: 1px solid transparent !important;
            background-color: #ffffff;
        }
        .chat-item:hover {
            background-color: #F1F5F9 !important;
            transform: translateY(-1px);
        }
        .chat-item.active {
            background-color: #ffffff !important;
            border-color: var(--primary) !important;
            box-shadow: 0 4px 15px rgba(232, 91, 20, 0.1) !important;
        }

        /* Right Panel Premium */
        .conversation-panel {
            background-color: #ffffff !important;
        }
        .conv-header {
            background-color: rgba(255, 255, 255, 0.95) !important;
            backdrop-filter: blur(10px);
            border-bottom: 1px solid #E2E8F0 !important;
            padding: 15px 30px !important;
            box-shadow: 0 2px 10px rgba(0,0,0,0.02) !important;
        }
        .client-info img {
            border-radius: 50% !important;
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
        }
        .icon-btn {
            background-color: #F8FAFC !important;
            border: 1px solid #E2E8F0 !important;
            border-radius: 50% !important;
            width: 40px !important;
            height: 40px !important;
            color: #64748B !important;
            transition: all 0.3s ease !important;
        }
        .icon-btn:hover {
            background-color: var(--primary) !important;
            color: white !important;
            border-color: var(--primary) !important;
            transform: translateY(-2px);
            box-shadow: 0 4px 10px rgba(232, 91, 20, 0.2);
        }

        /* Chat Bubbles */
        .messages-area {
            background-color: #F8FAFC !important;
            background-image: radial-gradient(#CBD5E1 1.5px, transparent 1.5px) !important;
            background-size: 18px 18px !important;
            padding: 30px !important;
        }
        .msg-bubble {
            border-radius: 18px !important;
            padding: 12px 18px !important;
            box-shadow: 0 2px 5px rgba(0,0,0,0.05) !important;
            font-size: 0.95rem !important;
            line-height: 1.5 !important;
        }
        .msg.sent .msg-bubble {
            background: linear-gradient(135deg, #E85B14 0%, #ff7a33 100%) !important;
            color: white !important;
            border-bottom-right-radius: 4px !important;
        }
        .msg.received .msg-bubble {
            background-color: #ffffff !important;
            color: var(--text-main) !important;
            border-bottom-left-radius: 4px !important;
            border: 1px solid #E2E8F0;
        }

        /* Input Area Premium */
        .input-area {
            background-color: #ffffff !important;
            border-top: 1px solid #E2E8F0 !important;
            padding: 20px 30px !important;
        }
        .input-box {
            background-color: #F8FAFC !important;
            border-radius: 24px !important;
            padding: 5px 10px !important;
            border: 1px solid #E2E8F0 !important;
            display: flex;
            align-items: center;
        }
        .input-box textarea {
            background: transparent !important;
            border: none !important;
            padding: 10px 15px !important;
            font-size: 0.95rem !important;
        }
        .send-btn {
            background-color: var(--primary) !important;
            border-radius: 50% !important;
            width: 40px !important;
            height: 40px !important;
            box-shadow: 0 4px 10px rgba(232, 91, 20, 0.3) !important;
            transition: transform 0.2s;
        }
        .send-btn:hover {
            transform: scale(1.05);
        }

        /* Profile Sidebar Premium */
        .profile-preview {
            border-left: 1px solid #E2E8F0 !important;
            background-color: #F8FAFC !important;
            box-shadow: -5px 0 15px rgba(0,0,0,0.03) !important;
        }
        .profile-card {
            background-color: #ffffff !important;
            border-radius: 16px !important;
            padding: 30px 20px !important;
            box-shadow: 0 4px 15px rgba(0,0,0,0.03) !important;
            border: 1px solid #E2E8F0;
        }
        .profile-details .detail-group {
            background-color: #ffffff !important;
            border-radius: 12px !important;
            padding: 15px !important;
            border: 1px solid #E2E8F0;
            margin-bottom: 10px;
        }
        .emoji-picker {
            display: none;
            position: absolute;
            bottom: 80px;
            left: 20px;
            background: #ffffff;
            border: 1px solid #E2E8F0;
            border-radius: 12px;
            width: 280px;
            max-height: 200px;
            overflow-y: auto;
            box-shadow: 0 10px 25px rgba(0,0,0,0.1);
            z-index: 1000;
            padding: 10px;
            flex-wrap: wrap;
            gap: 5px;
        }
        .emoji-picker.show {
            display: flex;
        }
        .emoji-btn {
            background: transparent;
            border: none;
            font-size: 1.5rem;
            cursor: pointer;
            border-radius: 8px;
            padding: 5px;
            transition: transform 0.2s;
        }
        .emoji-btn:hover {
            transform: scale(1.2);
            background: #F1F5F9;
        }

        /* [COM-04] Semáforo SLA en vivo */
        @keyframes pulseSlaRed {
            0% { box-shadow: 0 0 0 0 rgba(239, 68, 68, 0.45); }
            70% { box-shadow: 0 0 0 6px rgba(239, 68, 68, 0); }
            100% { box-shadow: 0 0 0 0 rgba(239, 68, 68, 0); }
        }
        .sla-pill {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            border-radius: 999px;
            padding: 2px 8px;
            font-size: 0.65rem;
            font-weight: 700;
            letter-spacing: 0.2px;
        }
        .sla-pill.sla-green {
            background-color: #ECFDF5;
            color: #047857;
            border: 1px solid #A7F3D0;
        }
        .sla-pill.sla-yellow {
            background-color: #FFFBEB;
            color: #B45309;
            border: 1px solid #FDE68A;
        }
        .sla-pill.sla-red {
            background-color: #FEF2F2;
            color: #DC2626;
            border: 1px solid #FECACA;
            animation: pulseSlaRed 1.8s infinite;
        }
        .sla-pill.sla-replied {
            background-color: #F8FAFC;
            color: #64748B;
            border: 1px solid #E2E8F0;
            font-weight: 600;
        }

        /* [COM-02] Colores oficiales enlazados con las 6 columnas del Tablero Kanban */
        .chat-item[class*="stage-"]::after { display: none !important; }
        .chat-item.stage-NUEVO_LEAD     { border-left: 4px solid #3B82F6 !important; }
        .chat-item.stage-COTIZADO       { border-left: 4px solid #8B5CF6 !important; }
        .chat-item.stage-EN_NEGOCIACION { border-left: 4px solid #F59E0B !important; }
        .chat-item.stage-PAGO_PENDIENTE { border-left: 4px solid #E85B14 !important; }
        .chat-item.stage-GANADO         { border-left: 4px solid #10B981 !important; }
        .chat-item.stage-PERDIDO        { border-left: 4px solid #EF4444 !important; }

        .kanban-stage-pill {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            border-radius: 999px;
            padding: 2px 8px;
            font-size: 0.63rem;
            font-weight: 700;
            margin-left: 4px;
            font-variant-numeric: tabular-nums;
        }
        .kanban-stage-pill.stage-NUEVO_LEAD, .deal-header-chip.stage-NUEVO_LEAD {
            background-color: #EFF6FF !important;
            color: #1D4ED8 !important;
            border: 1px solid #BFDBFE !important;
        }
        .kanban-stage-pill.stage-COTIZADO, .deal-header-chip.stage-COTIZADO {
            background-color: #F5F3FF !important;
            color: #6D28D9 !important;
            border: 1px solid #DDD6FE !important;
        }
        .kanban-stage-pill.stage-EN_NEGOCIACION, .deal-header-chip.stage-EN_NEGOCIACION {
            background-color: #FFFBEB !important;
            color: #B45309 !important;
            border: 1px solid #FDE68A !important;
        }
        .kanban-stage-pill.stage-PAGO_PENDIENTE, .deal-header-chip.stage-PAGO_PENDIENTE {
            background-color: #FFF7ED !important;
            color: #C2410C !important;
            border: 1px solid #FDBA74 !important;
        }
        .kanban-stage-pill.stage-GANADO, .deal-header-chip.stage-GANADO {
            background-color: #ECFDF5 !important;
            color: #047857 !important;
            border: 1px solid #A7F3D0 !important;
        }
        .kanban-stage-pill.stage-PERDIDO, .deal-header-chip.stage-PERDIDO {
            background-color: #FEF2F2 !important;
            color: #DC2626 !important;
            border: 1px solid #FECACA !important;
        }

        /* [COM-01] Contador regresivo Ventana Meta 24h y Bloqueo Automático */
        .meta-window-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            border-radius: 999px;
            padding: 4px 12px;
            font-size: 0.76rem;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
            transition: all 0.2s ease;
        }
        .meta-window-pill.win-open {
            background-color: #ECFDF5;
            color: #059669;
            border: 1px solid #A7F3D0;
        }
        .meta-window-pill.win-warn {
            background-color: #FFFBEB;
            color: #D97706;
            border: 1px solid #FDE68A;
        }
        .meta-window-pill.win-crit {
            background-color: #FEF2F2;
            color: #DC2626;
            border: 1px solid #FECACA;
            animation: pulseSlaRed 1.5s infinite;
        }
        .meta-window-pill.win-expired {
            background-color: #FEF2F2;
            color: #B91C1C;
            border: 1px solid #FCA5A5;
        }
        .expired-window-banner {
            display: none;
            background: linear-gradient(135deg, #FFF7ED 0%, #FEF2F2 100%);
            border: 1px solid #FDBA74;
            border-radius: 16px;
            padding: 12px 16px;
            margin-bottom: 10px;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
        }
        .expired-window-banner.active {
            display: flex;
        }
        .input-box.locked-24h {
            opacity: 0.55;
            background-color: #F1F5F9 !important;
            pointer-events: none;
        }
        .deal-header-chip {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            border-radius: 999px;
            padding: 4px 11px;
            font-size: 0.74rem;
            font-weight: 700;
            background-color: #EFF6FF;
            color: #1D4ED8;
            border: 1px solid #BFDBFE;
            cursor: pointer;
            transition: all 0.2s;
        }
        .deal-header-chip:hover {
            background-color: #DBEAFE;
            transform: translateY(-1px);
        }

        /* [SPRINT 3: IA-01 & IA-02] Copiloto IA de Resumen 3 Viñetas, Tono y Sentimiento */
        .sentiment-pill {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            border-radius: 999px;
            padding: 3px 10px;
            font-size: 0.7rem;
            font-weight: 700;
            transition: all 0.2s ease;
        }
        .sentiment-pill.sent-sm {
            padding: 2px 8px;
            font-size: 0.63rem;
            margin-left: 4px;
        }
        .sentiment-pill.sent-SATISFECHO {
            background-color: #ECFDF5;
            color: #047857;
            border: 1px solid #A7F3D0;
        }
        .sentiment-pill.sent-NEUTRO {
            background-color: #F8FAFC;
            color: #475569;
            border: 1px solid #CBD5E1;
        }
        .sentiment-pill.sent-URGENTE_MOLESTO {
            background-color: #FEF2F2;
            color: #DC2626;
            border: 1px solid #FECACA;
            animation: pulseSlaRed 1.8s infinite;
        }
        .btn-ia-copilot {
            background: linear-gradient(135deg, #6D28D9 0%, #8B5CF6 100%) !important;
            color: #ffffff !important;
            border: none !important;
            box-shadow: 0 3px 10px rgba(109, 40, 217, 0.22);
            font-size: 0.76rem !important;
            padding: 6px 12px !important;
            transition: all 0.2s ease;
        }
        .btn-ia-copilot:hover:not(:disabled) {
            transform: translateY(-1px);
            box-shadow: 0 5px 14px rgba(109, 40, 217, 0.32);
            color: #ffffff !important;
        }
        .btn-ia-copilot:disabled {
            opacity: 0.65;
            cursor: not-allowed;
        }
        .ia-summary-banner {
            display: none;
            background: linear-gradient(135deg, #F5F3FF 0%, #FDF4FF 100%);
            border-bottom: 1px solid #DDD6FE;
            padding: 12px 26px;
            box-shadow: inset 0 -1px 0 rgba(139, 92, 246, 0.12);
        }
        .ia-summary-banner.active {
            display: block;
        }
        .ia-summary-list {
            margin: 6px 0 0 0;
            padding-left: 18px;
            font-size: 0.84rem;
            color: #1E293B;
            line-height: 1.45;
        }
        .ia-summary-list li {
            margin-bottom: 3px;
        }
        .ia-tone-select {
            width: auto !important;
            max-width: 175px;
            border-radius: 999px !important;
            font-size: 0.75rem !important;
            font-weight: 600;
            padding: 4px 28px 4px 12px !important;
            border-color: #DDD6FE !important;
            background-color: #F5F3FF !important;
            color: #5B21B6 !important;
        }

        /* [SPRINT 4: OMN-01] Grabadora de Notas de Voz MediaRecorder */
        .voice-mic-btn {
            background-color: #F1F5F9 !important;
            color: #475569 !important;
            border: 1px solid #E2E8F0 !important;
            border-radius: 50% !important;
            width: 38px !important;
            height: 38px !important;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-right: 6px;
            transition: all 0.2s ease;
            flex-shrink: 0;
        }
        .voice-mic-btn:hover:not(:disabled) {
            background-color: #FEF2F2 !important;
            color: #DC2626 !important;
            border-color: #FECACA !important;
            transform: scale(1.05);
        }
        .voice-recorder-bar {
            display: none;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            background: linear-gradient(135deg, #FEF2F2 0%, #FFF7ED 100%);
            border: 1px solid #FECACA;
            border-radius: 24px;
            padding: 8px 14px;
        }
        .voice-recorder-bar.active {
            display: flex;
        }
        .voice-rec-dot {
            width: 11px;
            height: 11px;
            border-radius: 50%;
            background-color: #EF4444;
            display: inline-block;
            animation: pulseSlaRed 1.2s infinite;
        }
        .voice-wave-bars {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            height: 18px;
        }
        .voice-wave-bars span {
            width: 3px;
            border-radius: 2px;
            background-color: #E85B14;
            animation: voiceWaveAnim 0.9s ease-in-out infinite;
        }
        .voice-wave-bars span:nth-child(1) { height: 7px; animation-delay: 0.0s; }
        .voice-wave-bars span:nth-child(2) { height: 14px; animation-delay: 0.15s; }
        .voice-wave-bars span:nth-child(3) { height: 18px; animation-delay: 0.3s; }
        .voice-wave-bars span:nth-child(4) { height: 11px; animation-delay: 0.45s; }
        .voice-wave-bars span:nth-child(5) { height: 16px; animation-delay: 0.6s; }
        @keyframes voiceWaveAnim {
            0%, 100% { transform: scaleY(0.45); opacity: 0.65; }
            50% { transform: scaleY(1); opacity: 1; }
        }
    </style>
</head>
<body>
    <?php renderHeader('Centro de Mensajes'); ?>
    <div class="app-container">

    <!-- Sidebar Navigation -->

    <!-- Main Layout -->
    <main class="main-content">
        
        <!-- Chats Panel (Left Column) -->
        <section class="chats-panel">
            <header class="chats-header">
                <div class="d-flex align-items-center justify-content-between mb-2 flex-wrap gap-2">
                    <h2 class="mb-0">Conversaciones</h2>
                    <div class="d-flex align-items-center gap-2">
                        <?php if (intval($agente['id'] ?? 0) > 1): ?>
                        <button type="button" id="btnAvailabilityToggle" class="btn btn-sm rounded-pill fw-bold d-inline-flex align-items-center gap-1" style="font-size: 0.72rem; padding: 4px 10px; background:#ECFDF5; color:#059669; border:1px solid #A7F3D0;" title="Estado para Enrutamiento Automático Round-Robin">
                            <i class="bi bi-circle-fill" style="font-size:0.48rem;"></i> <span>En línea</span>
                        </button>
                        <?php endif; ?>
                        <button type="button" id="btnSlaSoundToggle" class="btn btn-sm btn-light border rounded-circle d-inline-flex align-items-center justify-content-center p-0" style="width: 30px; height: 30px; font-size: 0.9rem; color:#475569;" title="Activar/Silenciar Alerta Sonora SLA (>15 min)">
                            <i class="bi bi-volume-up-fill text-success"></i>
                        </button>
                        <?php if (hasPermission('pipeline')): ?>
                        <a href="../pipeline/pipeline.php" class="btn btn-sm rounded-pill fw-bold text-decoration-none d-inline-flex align-items-center gap-1" style="font-size: 0.74rem; padding: 4px 12px; background:rgba(232,91,20,0.1); color:#E85B14; border:1px solid rgba(232,91,20,0.28);" title="Abrir Tablero Kanban de Embudo de Ventas">
                            <i class="bi bi-kanban-fill"></i> <span>Kanban</span>
                        </a>
                        <?php endif; ?>
                    </div>
                </div>
                <!-- Search -->
                <div class="search-bar mb-2">
                    <i class="fa-solid fa-search"></i>
                    <input type="text" autocomplete="off" placeholder="Buscar cliente, número...">
                </div>
                
                <!-- Filter Sede -->
                <?php
                $con = getDbConnection('core');
                $sedes = [];
                if ($con) {
                    $stmtSedes = $con->prepare("SELECT id, nombre_sede FROM sedes WHERE estado = 'ACTIVO'");
                    if ($stmtSedes && $stmtSedes->execute()) {
                        $resSedes = $stmtSedes->get_result();
                        while ($resSedes && ($row = $resSedes->fetch_assoc())) {
                            $sedes[] = $row;
                        }
                        $stmtSedes->close();
                    }
                }
                $agente_actual = getAgenteInfo();
                $user_assigned_sede = isset($agente_actual['id_sede']) ? intval($agente_actual['id_sede']) : 0;
                ?>
                <div class="mb-2">
                    <?php 
                    $rol_agente = strtoupper(trim($agente_actual['rol'] ?? ''));
                    $agente_id_num = intval($agente_actual['id'] ?? 0);
                    $is_master = ($agente_id_num === 1 || $rol_agente === 'MASTER' || $rol_agente === 'MASTER CI');
                    $is_operador = (!$is_master && ($rol_agente === 'OPERADOR' || $rol_agente === 'AGENTE' || $rol_agente === '3'));
                    
                    if ($is_master): 
                        // Únicamente los usuarios Master ven el selector desplegable de Sedes
                    ?>
                        <select id="filterSede" autocomplete="off" class="form-select form-select-sm mb-2" style="border-radius: 20px; padding: 6px 15px; border-color: #E2E8F0; font-size: 0.85rem; color: #475569; background-color: #F8FAFC;">
                            <option value="">Todas las Sedes</option>
                            <?php foreach ($sedes as $s): ?>
                                <option value="<?= $s['id'] ?>"><?= htmlspecialchars($s['nombre_sede']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php else: ?>
                        <input type="hidden" id="filterSede" value="<?= $user_assigned_sede ?>">
                    <?php endif; ?>

                    <?php if (!$is_operador): ?>
                        <select id="filterOperador" autocomplete="off" class="form-select form-select-sm" style="border-radius: 20px; padding: 6px 15px; border-color: #E2E8F0; font-size: 0.85rem; color: #475569; background-color: #F8FAFC;">
                            <option value="">Todos los Operadores</option>
                        </select>
                    <?php endif; ?>
                </div>

                <!-- [COM-04] Resumen Semáforo SLA en vivo + Configuración rápida para Master/Admin -->
                <?php
                $sla_init_cfg = function_exists('starfi_get_sla_config')
                    ? starfi_get_sla_config($con, $is_master ? 0 : $user_assigned_sede)
                    : ['verde_max_min' => 5, 'amarillo_max_min' => 15, 'round_robin_online_min' => 5, 'alerta_sonora_activa' => 1];
                $v_min_init = intval($sla_init_cfg['verde_max_min']);
                $a_min_init = intval($sla_init_cfg['amarillo_max_min']);
                ?>
                <div id="slaSummaryStrip" class="d-flex align-items-center justify-content-between px-2 py-1 mb-2 rounded-3" style="background:#F8FAFC; border:1px solid #E2E8F0; font-size:0.7rem;">
                    <span class="text-muted fw-semibold d-inline-flex align-items-center gap-1">
                        <i class="bi bi-speedometer2"></i> SLA:
                        <?php if (!$is_operador): ?>
                        <button type="button" id="btnQuickSlaConfig" class="btn btn-sm p-0 border-0 text-secondary ms-1" style="line-height:1; font-size:0.76rem;" title="Configurar tiempos del Semáforo SLA">
                            <i class="bi bi-gear-fill"></i>
                        </button>
                        <?php endif; ?>
                    </span>
                    <span class="text-success fw-bold" id="slaWrapGreen" title="Menos de <?= $v_min_init ?> min sin respuesta humana">🟢 <span id="slaCountGreen">0</span> <small class="fw-normal" id="slaLabelGreen">&lt;<?= $v_min_init ?>m</small></span>
                    <span class="text-warning-emphasis fw-bold" id="slaWrapYellow" title="Entre <?= $v_min_init ?> y <?= $a_min_init ?> min sin respuesta humana">🟡 <span id="slaCountYellow">0</span> <small class="fw-normal" id="slaLabelYellow"><?= $v_min_init ?>-<?= $a_min_init ?>m</small></span>
                    <span class="text-danger fw-bold" style="cursor:pointer;" id="slaQuickFilterRed" title="Más de <?= $a_min_init ?> min sin respuesta humana (clic para filtrar)">🔴 <span id="slaCountRed">0</span> <small class="fw-normal" id="slaLabelRed">&gt;<?= $a_min_init ?>m</small></span>
                </div>

                <!-- Tabs -->
                <div class="tabs">
                    <button class="tab active" data-target="todos">Todos</button>
                    <?php if (!$is_operador): ?>
                        <button class="tab" data-target="clientes"><i class="fa-solid fa-user me-1"></i> Clientes</button>
                        <button class="tab" data-target="campanas"><i class="fa-solid fa-bullhorn me-1"></i> Difusión</button>
                        <button class="tab" data-target="ventas"><i class="fa-solid fa-shopping-bag me-1"></i> Ventas</button>
                    <?php endif; ?>
                    <button class="tab" data-target="sla-critico" id="tabSlaCritico" title="Conversaciones con más de <?= $a_min_init ?> min sin respuesta humana"><i class="fa-solid fa-bell text-danger me-1"></i> <span id="slaTabCriticoLabel">SLA &gt;<?= $a_min_init ?>m</span> <span class="badge bg-danger ms-1" id="badgeSlaCritico" style="display:none;">0</span></button>
                    <button class="tab" data-target="urgentes" id="tabSentUrgentes" title="Conversaciones con sentimiento Urgente/Molesto detectado por IA"><i class="fa-solid fa-fire-flame-curved text-danger me-1"></i> Urgentes</button>
                    <button class="tab" data-target="no-leido">No Leído <span class="badge" id="badgeNoLeidos" style="display:none;">0</span></button>
                    <button class="tab" data-target="cerrados">Cerrados</button>
                </div>
            </header>

            <!-- Chat List -->
            <div class="chat-list" id="chatList">
                <div class="text-center p-4 mt-4">
                    <div class="spinner-border text-secondary mb-2" role="status"></div>
                    <p class="text-muted" style="font-size: 0.85rem;">Conectando al servidor...</p>
                </div>
            </div>
        </section>

        <!-- Active Conversation Panel (Right Column) -->
        <section class="conversation-panel" style="position: relative;">
            
            <!-- Empty State -->
            <div id="emptyState" style="display:flex; flex-direction:column; align-items:center; justify-content:center; width:100%; height:100%;" class="text-muted">
                <i class="fa-solid fa-comments fs-1 mb-3 opacity-50"></i>
                <h5>Bienvenido al Centro de Mensajes</h5>
                <p>Selecciona una conversación de la lista para comenzar a chatear.</p>
            </div>

            <!-- Active Chat View (Oculto hasta seleccionar) -->
            <div id="activeChatView" style="display:none; flex-direction:column; height:100%; width:100%;">
                <!-- Header -->
                <header class="conv-header">
                    <div class="client-info">
                        <button class="mobile-back-btn" id="btnBackToChats"><i class="fa-solid fa-arrow-left"></i></button>
                        <img id="chatHeaderImg" src="data:image/gif;base64,R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=" alt="Avatar" style="background-color: #F3F4F6;">
                        <div>
                            <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                <h3 id="chatHeaderName" style="margin: 0; font-size: 1.15rem; font-weight: 700;">...</h3>
                                <span id="chatHeaderSede" class="badge bg-dark rounded-pill px-2 py-0.5 text-white" style="font-size: 0.7rem; background-color: #37414A !important; display: none;"><i class="fa-solid fa-store me-1"></i> <span>...</span></span>
                                <!-- [COM-01] Contador regresivo Ventana Meta 24h -->
                                <span id="metaWindowBadge" class="meta-window-pill win-open" style="display:none;" title="Tiempo restante de la Ventana Gratuita de 24h de Meta">
                                    <i class="fa-regular fa-clock"></i> <span id="metaWindowTimerText">24:00:00</span>
                                </span>
                                <!-- [COM-02] Chip rápido de Embudo y Monto USD -->
                                <span id="btnQuickDeal" class="deal-header-chip" title="Actualizar Etapa del Embudo y Monto Estimado USD">
                                    <i class="bi bi-cash-coin"></i> <span id="chatDealChipText">Nuevo Lead · $0.00</span>
                                </span>
                                <!-- [IA-02] Etiqueta Automática de Sentimiento del Cliente -->
                                <span id="chatSentimentBadge" class="sentiment-pill sent-NEUTRO" data-sentimiento="NEUTRO" style="cursor:pointer;" title="Sentimiento detectado por IA (clic para cambiar o re-evaluar)">
                                    😐 <span>Neutro</span>
                                </span>
                            </div>
                            <span id="chatHeaderPhone">...</span>
                        </div>
                    </div>
                    <div class="conv-actions">
                        <button type="button" class="btn btn-sm rounded-pill fw-bold text-white me-1" id="btnQuickQuotePdf" style="background: linear-gradient(135deg, #E85B14 0%, #FF7A33 100%); border: none; font-size: 0.76rem; padding: 6px 12px; box-shadow: 0 3px 10px rgba(232,91,20,0.22);" title="Cotizador Rápido PDF membretado por sede con envío a WhatsApp y registro en Embudo">
                            <i class="fa-solid fa-file-invoice-dollar me-1"></i> Cotizar PDF
                        </button>
                        <button type="button" class="btn btn-sm rounded-pill fw-bold btn-ia-copilot me-1" id="btnIaSummarize" title="Resumen ejecutivo en 3 viñetas con IA antes de intervenir">
                            <i class="fa-solid fa-wand-magic-sparkles me-1"></i> Resumir IA
                        </button>
                        <button class="icon-btn position-relative" title="Tareas, Recordatorios y Agenda Comercial del Cliente" id="btnHeaderClientAgenda" style="color:#0EA5E9 !important;">
                            <i class="fa-solid fa-calendar-check"></i>
                            <span id="badgeClientTasksCount" class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="display:none; font-size:0.62rem; padding:2px 5px;">0</span>
                        </button>
                        <button class="icon-btn" title="Reactivar con Plantilla Oficial Meta" id="btnHeaderMetaTemplate" style="color:#E85B14 !important;"><i class="fa-brands fa-whatsapp"></i></button>
                        <button class="icon-btn" title="Ver Perfil 360" id="btnToggleProfile"><i class="fa-solid fa-id-card"></i></button>
                        <button class="icon-btn" title="Reasignar" id="btnReasign"><i class="fa-solid fa-user-plus"></i></button>
                        <button class="icon-btn" title="Cerrar Chat" id="btnCloseChat"><i class="fa-solid fa-check"></i></button>
                    </div>
                </header>

                <!-- [IA-01] Tarjeta de Resumen Ejecutivo IA en 3 Viñetas -->
                <div id="iaSummaryCard" class="ia-summary-banner">
                    <div class="d-flex align-items-center justify-content-between gap-2">
                        <div class="d-flex align-items-center gap-2">
                            <span class="badge rounded-pill px-2 py-1 text-white" style="background: linear-gradient(135deg, #6D28D9, #8B5CF6); font-size: 0.7rem;">
                                <i class="fa-solid fa-wand-magic-sparkles me-1"></i> Resumen Ejecutivo IA (3 Viñetas)
                            </span>
                            <small class="text-muted fw-semibold" id="iaSummarySourceBadge" style="font-size: 0.7rem;">Gemini IA</small>
                        </div>
                        <button type="button" class="btn btn-sm p-0 border-0 text-secondary" id="btnCloseIaSummary" title="Ocultar resumen">
                            <i class="fa-solid fa-xmark"></i>
                        </button>
                    </div>
                    <ul id="iaSummaryBulletsList" class="ia-summary-list"></ul>
                </div>

                <div class="messages-area" id="messagesArea">
                    <!-- Mensajes cargan aquí -->
                </div>

                <!-- Input Area -->
                <footer class="input-area" style="position:relative;">
                    <!-- [COM-01] Bloqueo automático al expirar Ventana Meta 24h -->
                    <div id="expiredWindowBanner" class="expired-window-banner">
                        <div class="d-flex align-items-center gap-2" style="flex: 1; min-width: 240px;">
                            <div class="rounded-circle d-flex align-items-center justify-content-center flex-shrink-0" style="width: 36px; height: 36px; background: rgba(239,68,68,0.12); color: #DC2626;">
                                <i class="fa-solid fa-lock"></i>
                            </div>
                            <div style="line-height: 1.35;">
                                <div class="fw-bold text-dark" style="font-size: 0.85rem;">Ventana Gratuita Meta de 24h Expirada</div>
                                <div class="text-muted" style="font-size: 0.76rem;">El envío libre está bloqueado por políticas de WhatsApp Cloud API. Envía una Plantilla Oficial aprobada para reactivar el chat (o escribe una Nota Interna).</div>
                            </div>
                        </div>
                        <button type="button" id="btnReactivateTemplate" class="btn btn-sm fw-bold text-white px-3 py-2 shadow-sm" style="background: linear-gradient(135deg, #E85B14, #FF7A33); border: none; border-radius: 999px; font-size: 0.8rem;">
                            <i class="fa-brands fa-whatsapp me-1"></i> Reactivar con Plantilla Oficial Meta
                        </button>
                    </div>

                    <div id="emojiPicker" class="emoji-picker">
                        <!-- Populated by JS -->
                    </div>
                    <div class="tools d-flex align-items-center flex-wrap gap-1 mb-2">
                        <input type="file" id="fileInput" autocomplete="off" style="display:none;" accept="image/*,application/pdf,video/mp4,image/webp">
                        <button class="tool-btn" id="btnAttach" title="Adjuntar"><i class="fa-solid fa-paperclip"></i></button>
                        <button class="tool-btn" id="btnTemplates" title="Respuestas Rápidas"><i class="fa-solid fa-bolt"></i></button>
                        <button class="tool-btn" id="btnEmoji" title="Emoji"><i class="fa-regular fa-face-smile"></i></button>
                        <button class="tool-btn" id="btnInternalNote" title="Nota Interna (Sólo Agentes)" style="margin-left: 6px; color: #9CA3AF;"><i class="fa-solid fa-user-secret"></i></button>
                        <div class="ms-auto d-inline-flex align-items-center gap-2 flex-wrap">
                            <select id="selIaTone" autocomplete="off" class="form-select form-select-sm ia-tone-select" title="Tono deseado para sugerir o mejorar respuesta con IA">
                                <option value="profesional">🎯 Tono Profesional</option>
                                <option value="empatico">🤝 Empático / Calmar</option>
                                <option value="cierre">💼 Cierre Comercial</option>
                                <option value="conciso">⚡ Breve y Directo</option>
                            </select>
                            <button type="button" class="btn btn-sm rounded-pill fw-bold btn-ia-copilot" id="btnIaSuggestReply" title="Sugiere una respuesta al cliente o mejora la redacción/tono de tu borrador">
                                <i class="fa-solid fa-wand-magic-sparkles me-1"></i> <span id="lblIaSuggestBtn">Sugerir Respuesta IA</span>
                            </button>
                        </div>
                    </div>
                    <div id="voiceRecorderBar" class="voice-recorder-bar mb-1">
                        <div class="d-flex align-items-center gap-2">
                            <span class="voice-rec-dot"></span>
                            <div class="voice-wave-bars" aria-hidden="true"><span></span><span></span><span></span><span></span><span></span></div>
                            <span class="fw-bold text-danger" id="voiceRecordTimer" style="font-variant-numeric: tabular-nums; font-size: 0.92rem;">00:00</span>
                            <span class="text-muted small d-none d-sm-inline" id="voiceRecordStatusLabel">Grabando nota de voz...</span>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <button type="button" class="btn btn-sm btn-outline-danger rounded-pill px-3 fw-semibold" id="btnVoiceCancel" title="Cancelar grabación">
                                <i class="fa-solid fa-trash-can me-1"></i> Cancelar
                            </button>
                            <button type="button" class="btn btn-sm text-white rounded-pill px-3 fw-bold shadow-sm" id="btnVoiceSend" style="background: linear-gradient(135deg, #E85B14, #FF7A33); border: none;" title="Detener y enviar nota de voz">
                                <i class="fa-solid fa-paper-plane me-1"></i> Enviar Nota
                            </button>
                        </div>
                    </div>
                    <div class="input-box" id="inputBoxContainer">
                        <textarea autocomplete="off" placeholder="Escribe un mensaje..." rows="1" id="chatInput"></textarea>
                        <button type="button" class="voice-mic-btn" id="btnVoiceRecord" title="Grabar Nota de Voz (MediaRecorder)"><i class="fa-solid fa-microphone"></i></button>
                        <button class="send-btn" id="sendBtn"><i class="fa-solid fa-paper-plane"></i></button>
                    </div>
                </footer>
            </div>
        </section>

    </main>

    <?php
    define('STARFI_MODALS_ALLOWED', true);
    require __DIR__ . '/modals_bandeja.php';
    ?>

    <!-- Toast Notification Container -->
    <div id="toastContainer" class="toast-container"></div>
    <div id="bandejaBootConfig" class="d-none"
         data-user-role="<?= htmlspecialchars(strtoupper(trim($agente['rol'] ?? 'AGENTE')), ENT_QUOTES, 'UTF-8') ?>"
         data-is-admin="<?= (in_array(strtoupper(trim($agente['rol'] ?? '')), ['MASTER', 'MASTER CI', 'ADMINISTRADOR', 'ADMIN', 'GERENTE']) || intval($agente['id'] ?? 0) === 1) ? '1' : '0' ?>"
         data-disponible-chat="<?= intval($agente['disponible_chat'] ?? 1) ?>"
         data-sla-config="<?= htmlspecialchars(json_encode($sla_init_cfg), ENT_QUOTES, 'UTF-8') ?>"></div>

    <!-- JavaScript Local Bootstrap -->
    <script src="../../assets/js/bootstrap.bundle.min.js"></script>
    <!-- Dependencias globales para modales (jQuery y SweetAlert2) -->
    <script src="../../assets/js/jquery-3.7.1.min.js"></script>
    <script src="../../assets/js/sweetalert2.all.min.js"></script>
    <script src="funciones_bandeja.js?v=<?= time() ?>"></script>
    </div>
</body>
</html>




