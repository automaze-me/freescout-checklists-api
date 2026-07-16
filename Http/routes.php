<?php

// The API routes rely on the API & Webhooks authentication middleware and the
// Checklists entities, so they are only registered when both modules are active.
if (!\Module::isActive('apiwebhooks') || !\Module::isActive('checklists')) {
    return;
}

Route::group([
    'middleware' => ['bindings', \Modules\ApiWebhooks\Http\Middleware\ApiAuth::class],
    'prefix'     => \Helper::getSubdirectory(true).'api/',
    'namespace'  => 'Modules\ChecklistsApi\Http\Controllers',
], function () {
    Route::get('/conversations/{conversationId}/checklist_items', 'ChecklistsApiController@listItems');
    Route::post('/conversations/{conversationId}/checklist_items', 'ChecklistsApiController@createItem');
    Route::put('/conversations/{conversationId}/checklist_items/{itemId}', 'ChecklistsApiController@updateItem');
    Route::delete('/conversations/{conversationId}/checklist_items/{itemId}', 'ChecklistsApiController@deleteItem');
});
