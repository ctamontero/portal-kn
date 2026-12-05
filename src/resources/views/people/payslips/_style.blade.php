<style>
    .slip { background: #fff; border: 1px solid #dfe5ee; border-radius: 10px; padding: 22px 26px; max-width: 820px; margin: 0 auto 18px; }
    .slip-head { display: flex; gap: 14px; align-items: center; border-bottom: 2px solid #173d91; padding-bottom: 10px; margin-bottom: 12px; }
    .slip-logo { height: 44px; }
    .slip-co { font-size: 16px; color: #173d91; }
    .slip-info { width: 100%; border-collapse: collapse; font-size: 13px; margin-bottom: 12px; }
    .slip-info th { text-align: left; color: #5b6b85; font-weight: 600; width: 16%; padding: 4px 6px; background: #f4f6fa; }
    .slip-info td { padding: 4px 8px; }
    .slip-cols { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; }
    .slip-cols h3 { font-size: 14px; margin: 6px 0; color: #173d91; }
    .slip-cols table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .slip-cols td, .slip-cols th { padding: 4px 6px; border-bottom: 1px solid #eef1f6; text-align: left; }
    .slip-cols .r { text-align: right; }
    .slip-cols tr.tot th { border-top: 1.5px solid #333; }
    .slip-net { font-size: 19px; margin: 16px 0 6px; text-align: right; }
    .slip-sign { display: grid; grid-template-columns: 1fr 1fr; gap: 50px; margin: 46px 10px 8px; text-align: center; font-size: 12px; color: #5b6b85; }
    .slip-sign div { border-top: 1px solid #333; padding-top: 4px; }
    .slip-foot { font-size: 10px; color: #8a96a8; text-align: center; margin-top: 10px; }
    @media print {
        .no-print, .alert { display: none !important; }
        .slip { border: 0; border-radius: 0; padding: 0; max-width: none; margin: 0; page-break-after: always; break-after: page; }
        .slip:last-child { page-break-after: auto; break-after: auto; }
        @page { size: letter; margin: 14mm; }
    }
    @media (max-width: 640px) { .slip-cols { grid-template-columns: 1fr; } .slip { padding: 14px; } .slip-info th { width: auto; } }
</style>
