# Netlify ভার্সন (smart-clinic-netlify\index.html) থেকে মেইন index.php তৈরি করে।
# Netlify-তে নতুন কিছু যোগ করলে শুধু এটা আবার চালান:
#   powershell -ExecutionPolicy Bypass -File tools\build_index.ps1
param(
    [string]$Source = (Join-Path $PSScriptRoot '..\..\smart-clinic-netlify\index.html')
)
$root = Split-Path $PSScriptRoot -Parent
$utf8 = New-Object System.Text.UTF8Encoding($false)

$html = [IO.File]::ReadAllText((Resolve-Path $Source), $utf8)
if ($html.Contains('<?')) { throw "Source HTML contains '<?' which would break PHP" }

$tpl = [IO.File]::ReadAllText((Join-Path $PSScriptRoot 'index_template.php'), $utf8)
$parts = $tpl -split '<!--ERP_HTML_START-->', 2
$prelude = $parts[0]
$inject = $parts[1].Trim()
$inject = "`n    <meta name=`"theme-color`" content=`"#2563eb`">`n    <link rel=`"manifest`" href=`"manifest.json`">`n" + $inject + "`n"

$marker = '<meta charset="UTF-8">'
$idx = $html.IndexOf($marker)
if ($idx -lt 0) { throw "meta charset not found" }
$idx += $marker.Length
$out = $prelude + $html.Substring(0, $idx) + $inject + $html.Substring($idx)

[IO.File]::WriteAllText((Join-Path $root 'index.php'), $out, $utf8)
[IO.File]::WriteAllText((Join-Path $root 'preview.html'), $html, $utf8)
Write-Host "index.php তৈরি হয়েছে ($($out.Length) chars), preview.html আপডেট হয়েছে"
