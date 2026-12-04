import { router } from '@inertiajs/react';
import { toast } from 'sonner';
import { index } from '@/routes/rooms';

/**
 * Reads the room page again after the room refused its viewer or closed
 * under the page (`useLiveRoom()`; docs/frontend.md rule 15 "The room
 * page"): a player who left, a closed room and a new version are answered
 * by the page itself, which then says which. A player the host removed —
 * and a room deleted under the page — are answered 404, as for any other
 * account (ADR 020 decision 5): the page then leads to «Oyunlar» and says
 * `gone` there, instead of the framework's error over a dead page. Nothing
 * of the room is read or said: the words are the same for both.
 */
export function reloadRoom(gone: string): void {
    router.reload({
        onHttpException: () => {
            router.visit(index.url(), {
                replace: true,
                onSuccess: () => {
                    toast.info(gone);
                },
            });

            return false;
        },
    });
}
