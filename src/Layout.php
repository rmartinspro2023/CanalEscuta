<?php

namespace CanalEscuta;

final class Layout
{
    public static function header(string $title): void
    {
        echo '<!doctype html><html lang="pt-BR"><meta charset="utf-8">';
        echo '<meta name="viewport" content="width=device-width,initial-scale=1">';
        echo '<title>' . Http::escape($title) . '</title>';
        echo '<style>
            :root{font-family:system-ui,sans-serif;color:#17202a;background:#f4f7f6}
            body{margin:0}header{background:#235347;color:white;padding:1rem}
            main{max-width:760px;margin:2rem auto;padding:0 1rem}
            .card{background:white;border-radius:12px;padding:1.5rem;box-shadow:0 4px 18px #1d3b3120}
            label{display:block;margin:.9rem 0 .35rem;font-weight:600}
            input,select,textarea{box-sizing:border-box;width:100%;padding:.75rem;border:1px solid #aab7b2;border-radius:8px;font-size:1rem}
            textarea{min-height:100px}button,.button{display:inline-block;border:0;border-radius:8px;background:#235347;color:white;padding:.75rem 1rem;text-decoration:none;cursor:pointer}
            .danger{background:#ffe4dc;border-left:5px solid #b33;padding:1rem}.muted{color:#667}            .message{border-bottom:1px solid #ddd;padding:.75rem 0}
            table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:.65rem;border-bottom:1px solid #ddd}
            nav a{color:white;margin-right:1rem}
            .admin-shell{max-width:1180px}.admin-top{display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap}
            .admin-nav{display:flex;gap:.5rem;flex-wrap:wrap}.admin-nav a{background:#235347;color:white;padding:.55rem .8rem;border-radius:8px;text-decoration:none}
            .admin-nav a[aria-current="page"]{background:#173d34;outline:2px solid #9cc4b7}
            .stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:1rem;margin:1.25rem 0}
            .stat{background:white;border-radius:12px;padding:1rem;box-shadow:0 4px 18px #1d3b3115}.stat strong{font-size:1.6rem;display:block}
            .filters{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:.75rem;align-items:end}
            .table-wrap{overflow-x:auto}.badge{display:inline-block;padding:.25rem .55rem;border-radius:999px;background:#e8f1ed}
            .badge.maxima{background:#ffe0dc;color:#8f1c12}.badge.alta{background:#fff0d6;color:#805400}
            .grid{display:grid;grid-template-columns:2fr 1fr;gap:1rem}.stack{display:grid;gap:1rem}
            .actions{display:flex;gap:.5rem;align-items:center;flex-wrap:wrap}.button.secondary{background:#60756d}
            .small{font-size:.875rem}.alert{padding:.75rem 1rem;border-radius:8px;background:#e8f1ed}
            @media(max-width:700px){.grid{grid-template-columns:1fr}}
        </style><header><strong>ESSERE — Canal de Escuta</strong></header>';
    }

    public static function footer(): void
    {
        echo '</main></html>';
    }
}
