@echo off
cd /d "%~dp0"
docker info >nul 2>&1 || goto :error
if not exist .bridge.env echo BRIDGE_DOMAIN=>.bridge.env
docker compose --env-file .bridge.env ps --status running -q bridge | findstr . >nul && goto :run
docker compose --env-file .bridge.env build || goto :error
docker compose --env-file .bridge.env run --rm --no-deps bridge setup || goto :error
:run
docker compose --env-file .bridge.env up -d --wait --wait-timeout 120 || goto :error
start "" http://127.0.0.1:8000
exit /b 0
:error
echo Check Docker Desktop is running and try again.
pause
exit /b 1
