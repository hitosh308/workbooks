<?php
declare(strict_types=1);

namespace App\Controller\Dev;

use App\Controller\AppController;
use Cake\Http\Exception\HttpException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Cake\Validation\Validator;
use function Cake\Core\env;

final class UiPreviewController extends AppController
{
    public const ERROR_CODES = [400, 401, 403, 404, 409, 410, 413, 422, 429, 500, 503];

    /**
     * Require an explicit opt-in within the development environment.
     */
    public static function enabled(): bool
    {
        return env('APP_ENV') === 'development' && env('UI_PREVIEW_ENABLED') === '1';
    }

    /**
     * @param string $screen Preview layout or HTTP status.
     * @return \Cake\Http\Response|null
     */
    public function index(string $screen = 'components'): ?Response
    {
        if (!self::enabled()) {
            throw new NotFoundException();
        }

        $route = ['_name' => 'ui-preview', 'screen' => $screen];
        $response = $this->getResponse()->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex');
        $this->setResponse($response);
        if (in_array((int)$screen, self::ERROR_CODES, true) && (string)(int)$screen === $screen) {
            $this->request->allowMethod(['get', 'head']);
            throw new HttpException('Preview exception', (int)$screen);
        }

        if (!in_array($screen, ['components', 'standard', 'exercise', 'admin'], true)) {
            throw new NotFoundException();
        }

        $this->request->allowMethod($screen === 'components' ? ['get', 'head', 'post'] : ['get', 'head']);
        if ($this->request->is('post')) {
            $data = $this->request->getData();
            $errors = (new Validator())
                ->scalar('name')
                ->requirePresence('name', 'create', '資格名を入力してください。')
                ->notEmptyString('name', '資格名を入力してください。')
                ->maxLength('name', 80, '資格名は80文字以内で入力してください。')
                ->validate($data);
            if (!$errors) {
                $this->Flash->success('サンプルフォームを確認しました。');

                return $this->redirect($route, 303);
            }

            $this->setResponse($response->withStatus(422));
            $this->set('formContext', ['schema' => [], 'errors' => $errors]);
        }

        $this->viewBuilder()->setLayout(match ($screen) {
            'exercise' => 'exercise',
            'admin' => 'admin',
            default => 'default',
        })->setTemplate($screen);

        return null;
    }
}
