<?php

namespace App\Controllers;

use App\Database;
use App\Helpers\ResponseHelper;
use App\Services\GeminiService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class AiController
{
    private const MAX_QUESTION_LENGTH = 2000;
    private const MAX_HISTORY_TURNS = 10;
    private const RECENT_TRANSACTIONS_LIMIT = 25;

    private function getUserId(Request $request): string
    {
        $user = $request->getAttribute('user');
        return (string)($user['id'] ?? '');
    }

    /**
     * Answer a user question using their Expense Tracker financial data and Gemini AI.
     * POST /api/ai/ask
     */
    public function ask(Request $request, Response $response): Response
    {
        $userId = $this->getUserId($request);
        $body = (array)$request->getParsedBody();

        $question = trim((string)($body['question'] ?? $body['message'] ?? ''));
        if ($question === '') {
            return ResponseHelper::error($response, 'Field "question" is required.', 422);
        }

        if (mb_strlen($question) > self::MAX_QUESTION_LENGTH) {
            return ResponseHelper::error(
                $response,
                'Question is too long. Maximum length is ' . self::MAX_QUESTION_LENGTH . ' characters.',
                422
            );
        }

        $history = is_array($body['history'] ?? null)
            ? array_slice($body['history'], -self::MAX_HISTORY_TURNS)
            : [];

        try {
            $context = $this->buildUserFinancialContext($userId);
            $systemInstruction = $this->buildSystemInstruction($context);

            $gemini = new GeminiService();
            $answer = $gemini->generateAnswer($systemInstruction, $question, $history);

            return ResponseHelper::success($response, [
                'question' => $question,
                'answer' => $answer,
                'model' => $gemini->getModel(),
            ], 'AI response generated successfully');
        } catch (\RuntimeException $e) {
            $code = $e->getCode();
            $status = ($code >= 400 && $code < 600) ? $code : 500;
            return ResponseHelper::error($response, $e->getMessage(), $status);
        } catch (\Throwable $e) {
            return ResponseHelper::error($response, 'Failed to process AI request: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Gather a compact snapshot of the authenticated user's accounts, categories, and transactions.
     */
    private function buildUserFinancialContext(string $userId): array
    {
        $accountsCol = Database::getCollection('accounts');
        $categoriesCol = Database::getCollection('categories');
        $transactionsCol = Database::getCollection('transactions');

        $accounts = [];
        $accountMap = [];
        $totalBalance = 0.0;

        foreach ($accountsCol->find(['user_fk' => $userId]) as $acc) {
            $id = (string)($acc['_id'] ?? $acc['id'] ?? '');
            $amount = round((float)($acc['amount'] ?? 0), 2);
            $title = (string)($acc['title'] ?? 'Account');
            $type = (string)($acc['type'] ?? '');

            $totalBalance += $amount;
            if ($id !== '') {
                $accountMap[$id] = $title;
            }
            $accounts[] = [
                'title' => $title,
                'type' => $type,
                'balance' => $amount,
            ];
        }

        $categoryMap = [];
        $categoryBudgets = [];
        foreach ($categoriesCol->find(['user_fk' => $userId]) as $cat) {
            $id = (string)($cat['_id'] ?? $cat['id'] ?? '');
            $name = (string)($cat['name'] ?? 'Uncategorized');
            if ($id !== '') {
                $categoryMap[$id] = $name;
            }
            $categoryBudgets[$name] = [
                'budget' => round((float)($cat['budget'] ?? 0), 2),
                'spent_this_month' => 0.0,
            ];
        }

        $currentMonth = date('Y-m');
        $monthIncome = 0.0;
        $monthExpense = 0.0;
        $allTimeIncome = 0.0;
        $allTimeExpense = 0.0;
        $recentTransactions = [];

        $txCursor = $transactionsCol->find(
            ['user_fk' => $userId],
            ['sort' => ['date' => -1, 'created_at' => -1]]
        );

        foreach ($txCursor as $tx) {
            $type = strtolower((string)($tx['type'] ?? 'expense'));
            $amount = round((float)($tx['amount'] ?? 0), 2);
            $date = (string)($tx['date'] ?? '');
            $catId = (string)($tx['category_fk'] ?? '');
            $accId = (string)($tx['account_fk'] ?? '');

            $catName = $categoryMap[$catId] ?? 'Uncategorized';
            $accName = $accountMap[$accId] ?? (string)($tx['account'] ?? 'Unknown');

            if ($type === 'income') {
                $allTimeIncome += $amount;
            } else {
                $allTimeExpense += $amount;
            }

            if ($date !== '' && str_starts_with($date, $currentMonth)) {
                if ($type === 'income') {
                    $monthIncome += $amount;
                } else {
                    $monthExpense += $amount;
                    if (!isset($categoryBudgets[$catName])) {
                        $categoryBudgets[$catName] = ['budget' => 0.0, 'spent_this_month' => 0.0];
                    }
                    $categoryBudgets[$catName]['spent_this_month'] = round(
                        $categoryBudgets[$catName]['spent_this_month'] + $amount,
                        2
                    );
                }
            }

            if (count($recentTransactions) < self::RECENT_TRANSACTIONS_LIMIT) {
                $recentTransactions[] = [
                    'date' => $date,
                    'type' => $type,
                    'amount' => $amount,
                    'category' => $catName,
                    'account' => $accName,
                    'description' => (string)($tx['description'] ?? ''),
                    'note' => (string)($tx['note'] ?? ''),
                ];
            }
        }

        return [
            'as_of_date' => date('Y-m-d'),
            'current_month' => $currentMonth,
            'total_balance' => round($totalBalance, 2),
            'this_month_summary' => [
                'income' => round($monthIncome, 2),
                'expenses' => round($monthExpense, 2),
                'net_savings' => round($monthIncome - $monthExpense, 2),
            ],
            'all_time_summary' => [
                'income' => round($allTimeIncome, 2),
                'expenses' => round($allTimeExpense, 2),
            ],
            'accounts' => $accounts,
            'categories_this_month' => $categoryBudgets,
            'recent_transactions' => $recentTransactions,
        ];
    }

    private function buildSystemInstruction(array $context): string
    {
        $jsonContext = json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return "You are the AI assistant for the user's Expense Tracker app.\n"
            . "Answer the user's questions clearly, concisely, and helpfully.\n"
            . "Use the authenticated user's financial data below when answering questions about their balances, spending, income, budgets, categories, accounts, or transactions.\n"
            . "If the data does not contain enough information (for example, transactions older than the recent list), state that clearly instead of guessing numbers.\n"
            . "For general personal-finance or app-usage questions, give practical, easy-to-follow answers.\n\n"
            . "USER_FINANCIAL_DATA_JSON:\n"
            . $jsonContext;
    }
}
