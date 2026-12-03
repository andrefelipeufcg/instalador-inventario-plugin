<?php

include '../../../inc/includes.php';

Session::checkRight('config', UPDATE);
Html::redirect(GlpiPlugin\Instaladorinventarioplugin\Settings::webPath('/admin'));
