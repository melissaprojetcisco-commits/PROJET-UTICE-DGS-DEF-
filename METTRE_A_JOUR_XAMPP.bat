@echo off
chcp 65001 >nul
REM =====================================================================
REM  Mise a jour de la plateforme DGS / DEF dans XAMPP (Windows)
REM  - fait une copie de securite de l'ancien dossier dgs
REM  - installe le nouveau dossier dgs (1_Plateforme\dgs)
REM  - garde api\config.php du poste (mots de passe, cles)
REM  - ne touche PAS a la base de donnees MySQL
REM  A lancer APRES avoir decompresse le zip (clic droit > Extraire tout).
REM =====================================================================
setlocal
set "SRC=%~dp01_Plateforme\dgs"
set "DST=C:\xampp\htdocs\dgs"

if not exist "%SRC%\index.html" (
  echo [ERREUR] Dossier introuvable : %SRC%
  echo Decompressez d'abord le zip ^(clic droit ^> Extraire tout^), puis relancez ce fichier.
  pause & exit /b 1
)
if not exist "C:\xampp\htdocs" (
  echo [ERREUR] C:\xampp\htdocs introuvable. XAMPP est-il installe dans C:\xampp ?
  pause & exit /b 1
)

for /f %%i in ('powershell -NoProfile -Command "Get-Date -Format yyyyMMdd_HHmm"') do set "QUAND=%%i"

if exist "%DST%" (
  echo 1/3  Copie de securite de l'ancien dossier vers C:\xampp\htdocs\dgs_ansyen_%QUAND% ...
  robocopy "%DST%" "C:\xampp\htdocs\dgs_ansyen_%QUAND%" /E /NFL /NDL /NJH /NJS /NP >nul
  if errorlevel 8 ( echo [ERREUR] Copie de securite impossible. Rien n'a ete modifie. & pause & exit /b 1 )
  if exist "%DST%\api\config.php" copy /Y "%DST%\api\config.php" "%TEMP%\dgs_config_garde.php" >nul
) else (
  echo 1/3  Premiere installation : pas d'ancien dossier.
)

echo 2/3  Installation des nouveaux fichiers dans %DST% ...
robocopy "%SRC%" "%DST%" /E /NFL /NDL /NJH /NJS /NP >nul
if errorlevel 8 ( echo [ERREUR] Copie des nouveaux fichiers impossible. L'ancien dossier est dans dgs_ansyen_%QUAND%. & pause & exit /b 1 )

echo 3/3  Configuration ...
if exist "%TEMP%\dgs_config_garde.php" (
  copy /Y "%TEMP%\dgs_config_garde.php" "%DST%\api\config.php" >nul
  del "%TEMP%\dgs_config_garde.php" >nul
  echo      api\config.php du poste conserve.
) else (
  if not exist "%DST%\api\config.php" (
    copy /Y "%DST%\api\config.example.php" "%DST%\api\config.php" >nul
    echo      api\config.php cree a partir du modele : pensez a le remplir.
  )
)

echo.
echo ==============================================================
echo  Mise a jour terminee.
echo  Ouvrez http://localhost/dgs/index et appuyez sur Ctrl + F5.
echo  Ancienne version gardee dans : C:\xampp\htdocs\dgs_ansyen_%QUAND%
echo  (vous pourrez supprimer ce dossier quand tout fonctionne)
echo ==============================================================
pause
endlocal
