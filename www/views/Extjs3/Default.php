<?php
/** @var mixed $data */
//Breaks forms with file inputs :(
//header('Content-Type: application/json;charset=utf-8');
echo \GO\Base\Data\JsonResponse::encode($data);
